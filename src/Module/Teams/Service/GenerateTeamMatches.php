<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Domain\PhaseStatus;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Phase;
use App\Module\Games\Contract\CatalogueEntry;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Module\Teams\Domain\RoundRobin;
use App\Module\Teams\Domain\TeamPairing;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Event\TeamMatchAnnounced;
use App\Module\Teams\Repository\TeamMatchRepository;
use App\Module\Teams\Repository\TeamRepository;
use App\Shared\Config\BetclashConfig;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Poser le round robin du dimanche (MVP-21, doc/03-flow-partie.md §6).
 *
 * C'est ici, et nulle part ailleurs, qu'un match d'équipe naît. Chacun part
 * `announced` et emporte son `TeamMatchAnnounced` : Betting l'écoute et ouvre
 * le marché avec l'amorce de la maison — le même enchaînement que
 * `PublishRound` déclenche pour les duels d'un tour, et le même rythme : les
 * marchés s'ouvrent tous ensemble, ils se ferment un par un au coup d'envoi.
 *
 * **Le service ne lève pas sur une partie mal préparée.** Il est appelé depuis
 * un handler de `EventPhaseChanged`, sur un bus `sync://`, après que
 * `ChangePhase::next()` a déjà flushé la fermeture et l'ouverture : une
 * exception remonterait jusqu'au desk et laisserait le commissaire devant une
 * erreur sur une partie qui a bougé, sans retour arrière. Moins de deux
 * équipes, aucun jeu d'équipe au catalogue, phase du dimanche pas encore
 * activée : il ne fait rien et le dit en rendant zéro.
 *
 * Il est donc **rattrapable** — le desk le rappelle une fois les équipes
 * saisies — et **idempotent** : une phase qui porte déjà son round robin n'en
 * reçoit pas un second.
 */
final readonly class GenerateTeamMatches
{
    public const string GESTURE = 'de poser les matchs d\'équipe';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private TeamRepository $teams,
        private TeamMatchRepository $matches,
        private CatalogueReaderInterface $catalogue,
        private BetclashConfig $config,
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * @return list<TeamMatch> les matchs posés, vide quand il n'y avait rien à poser
     */
    public function __invoke(Event $event): array
    {
        // Redondante avec la garde de phase — aucune phase n'est active tant
        // que la partie n'est pas lancée — et gardée telle quelle (MVP-19b,
        // #96). Poser le round robin ouvre six marchés d'un coup : la
        // déduction à deux pas ne suffit pas pour un geste de cette portée, et
        // c'est exactement ce que le 26 septembre a coûté.
        if (!$event->isRunning()) {
            return [];
        }

        $phase = $this->teamMatchesPhase($event);

        if (!$phase instanceof Phase || $this->matches->phaseHasMatches($phase)) {
            return [];
        }

        $teams = $this->teams->ofEvent($event);
        $games = $this->catalogue->forTeams($event);

        if (\count($teams) < 2 || [] === $games) {
            return [];
        }

        $pairings = RoundRobin::of(\array_map(
            static fn (Team $team): string => $team->getId()->toRfc4122(),
            $teams,
        ));

        $byId = [];

        foreach ($teams as $team) {
            $byId[$team->getId()->toRfc4122()] = $team;
        }

        $legsToWin = $this->config->teams->legsToWin;

        /** @var list<TeamMatch> $created */
        $created = $this->entityManager->wrapInTransaction(
            static function (EntityManagerInterface $entityManager) use ($phase, $pairings, $byId, $games, $legsToWin): array {
                $created = [];

                foreach ($pairings as $pairing) {
                    $match = new TeamMatch(
                        $phase,
                        $pairing->number,
                        $byId[$pairing->a],
                        $byId[$pairing->b],
                        self::gameOf($games, $pairing)->id,
                        $legsToWin,
                    );

                    $entityManager->persist($match);
                    $created[] = $match;
                }

                $entityManager->flush();

                return $created;
            },
        );

        foreach ($created as $match) {
            $this->bus->dispatch(new TeamMatchAnnounced(
                $match->getId(),
                $event->getId(),
                $match->getTeamA()->getId(),
                $match->getTeamA()->getName(),
                $match->getTeamB()->getId(),
                $match->getTeamB()->getName(),
            ));
        }

        return $created;
    }

    /**
     * La phase où poser les matchs : celle du programme qui les porte, et
     * seulement quand elle est **active**.
     *
     * Plus strict que `PublishRound`, qui laisse publier un tour sur une phase
     * encore `pending` — « on ne refuse que ce qui est certainement faux ». Ici
     * on le refuse, parce que poser le round robin **ouvre six marchés d'un
     * coup**. Les équipes se saisissent le samedi soir, à la phase du draft :
     * si le bouton de rattrapage acceptait une phase `pending`, la salle
     * parierait sur les matchs du dimanche dès la fin du draft, guichets
     * ouverts toute la nuit.
     *
     * Le chemin automatique n'en souffre pas : `ChangePhase` active la phase
     * suivante et la flushe **avant** d'annoncer le changement, donc elle est
     * déjà active quand le handler tourne.
     *
     * Une phase close ne rouvre rien non plus : ses matchs viendraient d'être
     * annulés par la clôture, et rien ne repasserait annuler ceux qu'on
     * poserait après.
     */
    private function teamMatchesPhase(Event $event): ?Phase
    {
        foreach ($event->getPhases() as $phase) {
            if (PhaseKind::TeamMatches === $phase->getKind() && PhaseStatus::Active === $phase->getStatus()) {
                return $phase;
            }
        }

        return null;
    }

    /**
     * Le jeu d'un match : le catalogue d'équipe parcouru dans son ordre, en
     * boucle s'il compte moins de jeux que le round robin de matchs. À quatre
     * équipes et six jeux d'équipe, chacun sort une fois.
     *
     * @param list<CatalogueEntry> $games
     */
    private static function gameOf(array $games, TeamPairing $pairing): CatalogueEntry
    {
        return $games[($pairing->number - 1) % \count($games)];
    }
}
