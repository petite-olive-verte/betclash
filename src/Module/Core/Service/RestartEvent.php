<?php

declare(strict_types=1);

namespace App\Module\Core\Service;

use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Event\EventRestarted;
use App\Module\Core\Repository\SessionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Le commissaire relance la partie avec les mêmes joueurs (#147).
 *
 * Une partie **neuve** reprend les joueurs, et l'ancienne s'archive intacte.
 * L'autre forme envisagée — la même partie, soldée par des écritures inverses —
 * a été écartée pour une raison qui n'est pas dans l'issue : le classement des
 * parieurs se calcule depuis le livre de comptes (requête de référence de
 * doc/02-base-de-donnees.md §10), pas depuis les mises. Solder laisserait donc
 * les nets d'avant dans le classement, et il faudrait apprendre à *chaque*
 * lecture du livre à ignorer une génération. Une partie neuve est partitionnée
 * par `event_id`, déjà clé de partition de toute la base (doc/02 §1) : aucune
 * requête de lecture ne change, rien n'est supprimé, et Duels, Teams, Titles et
 * Admin n'ont rien à faire — ils n'ont pas de données dans la partie neuve.
 *
 * Ce que le geste **ne** fait pas : solder l'archive. Ses duels en suspens
 * restent en suspens, ses marchés ouverts, ses mises non rendues. doc/03-flow-partie.md
 * §2 règle ce qu'emporte la fermeture d'une phase dans une partie *vivante*,
 * pas l'abandon d'une partie, et l'issue veut l'ancienne « intacte ». Fermer sa
 * phase aurait mis N annulations sur le chemin critique du geste, aurait pu
 * laisser la partie `running` sans phase active — un état où la section
 * Direction ne propose qu'un refus définitif — et, sur une phase de vote,
 * aurait fait dépouiller un bulletin incomplet.
 *
 * Ce que Core ne fait pas non plus : écrire chez les autres. Les cagnottes de
 * départ et le catalogue arrivent par `EventRestarted`, que Betting et Games
 * écoutent chacun pour sa table (doc/01-architecture.md §3.4).
 */
final readonly class RestartEvent
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private SessionRepository $sessions,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(Event $event): Event
    {
        // **Avant** la transaction, et non dedans : une exception qui remonte
        // d'un `wrapInTransaction` ferme le gestionnaire d'entités, et le desk
        // qui rattrape ce refus pour en faire un 422 relit ensuite la partie
        // pour rendre sa page — il n'obtiendrait qu'un incident.
        $event->refuseRestartUnlessLive();

        $restart = $this->entityManager->wrapInTransaction(
            fn (EntityManagerInterface $entityManager): Event => $this->rebuild($entityManager, $event),
        );

        // **Après** le commit, comme `JoinEvent` annonce l'arrivée d'un joueur :
        // un écouteur qui échoue laisse alors une partie neuve jouable, et non
        // une partie à moitié montée dont on ne saurait pas quoi faire.
        $this->bus->dispatch(new EventRestarted($event->getId(), $restart->getId()));

        return $restart;
    }

    private function rebuild(EntityManagerInterface $entityManager, Event $event): Event
    {
        $code = $event->getJoinCode();
        $slug = $event->getSlug();

        // L'ancienne libère code et slug **avant** que la nouvelle ligne
        // s'insère : `uniq_core_event_join_code` et `uniq_core_event_slug` sont
        // totaux et non différés. Deux temps et un `flush()` entre les deux,
        // exactement ce que `ChangePhase` s'impose pour `uniq_core_phase_active`.
        $event->stepAside(JoinCode::random(), $this->archiveSlug($event, $slug));
        $entityManager->flush();

        $restart = new Event(
            $event->getName(),
            $event->getEdition(),
            $slug,
            $event->getTimezone(),
            $event->getStartsAt(),
            $event->getEndsAt(),
            $code,
            // La relance rejoue la même partie : elle en garde les règles, et
            // non celles que `betclash.yaml` donnerait aujourd'hui (#171).
            $event->getRules(),
            // Une soirée de Noël relancée reste une soirée de Noël (#298).
            $event->getMode(),
        );
        $restart->open();
        $restart->restarts($event);
        $entityManager->persist($restart);

        foreach ($event->getPhases() as $phase) {
            $entityManager->persist(new Phase(
                $restart,
                $phase->getPosition(),
                $phase->getKind(),
                $phase->getLabel(),
                $phase->getStartsAt(),
                $phase->getSettings(),
            ));
        }

        foreach ($event->getParticipants() as $participant) {
            $this->carryOver($entityManager, $restart, $participant);
        }

        $entityManager->flush();

        return $restart;
    }

    /**
     * Le joueur repart : même pseudo, même avatar, même camp, et son téléphone
     * avec lui.
     *
     * Le statut n'est **pas** recopié : un forfait de la partie d'avant rejoue,
     * comme l'issue le tranche. Le lien de reprise non plus — c'est un jeton en
     * vol, il meurt avec la partie qu'il désignait.
     *
     * Repointer la session suffit à garder le téléphone : l'identité d'une
     * session anonyme se dérive de son participant, donc l'évènement en
     * découle, et le cookie n'est pas touché. Le drapeau staff vit sur la
     * session et non sur le participant : le desk reste le desk, et le
     * commissaire ne redonne pas le mot de passe devant la salle.
     */
    private function carryOver(EntityManagerInterface $entityManager, Event $restart, Participant $participant): void
    {
        $counterpart = new Participant(
            $restart,
            Nickname::fromString($participant->getNickname()),
            $participant->getAvatar(),
            $participant->getRole(),
        );

        // Une demande pour jouer encore sans réponse repart avec lui : le
        // greffier la trouvera dans la partie neuve (#264).
        if ($participant->wantsToPlay()) {
            $counterpart->askToPlay();
        }

        $entityManager->persist($counterpart);

        foreach ($this->sessions->activeOf($participant) as $session) {
            $session->moveTo($counterpart);
        }
    }

    /**
     * Le slug de l'archive : le canonique suffixé de son rang dans la lignée.
     *
     * Le canonique reste sur la partie **vivante**, et pas l'inverse :
     * `betclash:seed` et la préparation des tests de bout en bout résolvent la
     * partie par le slug de la configuration, et le laisser sur l'archive leur
     * ferait désigner une partie morte.
     *
     * Le rang se lit sur la lignée, pas sur un compteur, et il compte les
     * archives : la première porte `-r1`, et celle d'une troisième relance
     * `-r3`, deux parties l'ayant précédée.
     */
    private function archiveSlug(Event $event, string $slug): string
    {
        $rank = \count($event->lineage()) + 1;
        $suffix = '-r'.$rank;

        return \mb_substr($slug, 0, Event::SLUG_MAX_LENGTH - \strlen($suffix)).$suffix;
    }
}
