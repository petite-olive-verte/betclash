<?php

declare(strict_types=1);

namespace App\Module\Core\Service;

use App\Module\Core\Domain\Exception\InvalidPhase;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Event\EventPhaseChanged;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Module\Teams\Contract\SloganReaderInterface;
use App\Module\Teams\Contract\TeamSlogan;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Le commissaire fait avancer le programme (MVP-19,
 * doc/03-flow-partie.md §2) : lancer la partie, puis passer de phase en
 * phase, une à la fois et dans l'ordre.
 *
 * Core ferme et ouvre, rien de plus. Ce que la fermeture emporte — les duels
 * qu'on ne jouera plus, les mises à rendre — est l'affaire des modules qui
 * écoutent `EventPhaseChanged` (doc/01-architecture.md §3.4).
 *
 * **La dernière phase ne se ferme pas.** `EventFinder::joinable()` ne retient
 * qu'une partie `open` ou `running` : clore l'évènement rendrait le desk, le
 * mur et tous les téléphones introuvables d'un seul geste, le dimanche soir,
 * sans retour arrière. La cérémonie s'ouvrira sur la dernière phase et y
 * restera.
 *
 * **Le vote demande trois jeux** (décision de l'organisateur du 30 septembre
 * 2026, #179) : chacun en classe trois, et un catalogue plus court ne fait pas
 * un vrai scrutin. La règle se pose au lancement d'une partie qui a un vote,
 * là où l'on peut encore ajouter un jeu, et de nouveau à l'ouverture du vote,
 * au cas où des jeux d'équipe auraient été retirés le dimanche (ADR-043).
 */
final readonly class ChangePhase
{
    /** Chacun classe trois jeux : en dessous, pas de vrai scrutin (#179). */
    public const int VOTE_MINIMUM = 3;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
        private CatalogueReaderInterface $catalogue,
        private SloganReaderInterface $slogans,
    ) {
    }

    /** Lancer la partie : la première phase du programme s'ouvre. */
    public function start(Event $event): void
    {
        $refusal = $this->refusalToStart($event);

        if (null !== $refusal) {
            throw new InvalidPhase($refusal);
        }

        $event->start();
        $this->entityManager->flush();

        $this->announce($event, null, $event->getActivePhase());
    }

    /** Fermer la phase en cours et ouvrir la suivante. */
    public function next(Event $event): void
    {
        $current = $event->getActivePhase();

        if (!$current instanceof Phase) {
            throw new InvalidPhase('Cette partie n\'est pas lancée : il n\'y a pas de phase à quitter.');
        }

        $following = $event->getPhaseAfter($current);

        if (!$following instanceof Phase) {
            throw new InvalidPhase('C\'est la dernière phase du programme : il n\'y a rien après.');
        }

        $refusal = $this->refusalToOpen($event, $following);

        if (null !== $refusal) {
            throw new InvalidPhase($refusal);
        }

        // Deux écritures, dans cet ordre, et deux `flush()` : l'index partiel
        // `uniq_core_phase_active` n'admet qu'une phase active par évènement,
        // et il n'est pas différé. Tout envoyer d'un coup ferait dépendre la
        // réussite de l'ordre dans lequel Doctrine range ses `UPDATE` — vrai
        // aujourd'hui par l'ordre des phases, faux le jour où il change.
        $current->close();
        $this->entityManager->flush();

        $following->activate();
        $this->entityManager->flush();

        $this->announce($event, $current, $following);
    }

    /** Ce que le commissaire perdrait en passant à la suite, s'il passait. */
    public function following(Event $event): ?Phase
    {
        $current = $event->getActivePhase();

        return $current instanceof Phase ? $event->getPhaseAfter($current) : null;
    }

    /**
     * Ce qui empêche de lancer la partie — ou rien. Le desk et la vue
     * d'ensemble de l'organisateur l'affichent avant l'appui : on ajoute un
     * jeu avant, pas après un refus.
     *
     * Une partie sans phase de vote n'a pas de scrutin à remplir, et le
     * minimum de jeux ne la regarde pas (ADR-043).
     */
    public function refusalToStart(Event $event): ?string
    {
        return $event->hasPhase(PhaseKind::Vote) ? $this->tooFewGamesToVote($event, 'lancer la partie') : null;
    }

    /** Ce qui empêche d'ouvrir cette phase — ou rien. */
    public function refusalToOpen(Event $event, Phase $phase): ?string
    {
        return match ($phase->getKind()) {
            PhaseKind::Vote => $this->tooFewGamesToVote($event, 'ouvrir le vote'),
            PhaseKind::SloganVote => $this->tooFewSlogans($event),
            default => null,
        };
    }

    /** Un vote du slogan départage au moins deux slogans (#280). */
    private function tooFewSlogans(Event $event): ?string
    {
        $written = \count(\array_filter($this->slogans->slogans($event), static fn (TeamSlogan $slogan): bool => $slogan->written()));

        return $written >= 2 ? null : \sprintf(
            'Le vote du slogan départage au moins deux slogans, et %s : fais-les écrire avant d\'ouvrir le vote.',
            0 === $written ? 'aucun n\'est déposé' : 'un seul est déposé',
        );
    }

    private function tooFewGamesToVote(Event $event, string $gesture): ?string
    {
        $games = \count($this->catalogue->forDuels($event)) + \count($this->catalogue->forTeams($event));

        if ($games >= self::VOTE_MINIMUM) {
            return null;
        }

        return \sprintf(
            'Le vote du meilleur jeu en demande au moins %d, et le catalogue n\'en a que %d : ajoute des jeux avant de %s.',
            self::VOTE_MINIMUM,
            $games,
            $gesture,
        );
    }

    private function announce(Event $event, ?Phase $previous, ?Phase $next): void
    {
        $this->bus->dispatch(new EventPhaseChanged(
            $event->getId(),
            $previous?->getId(),
            $next?->getId(),
        ));
    }
}
