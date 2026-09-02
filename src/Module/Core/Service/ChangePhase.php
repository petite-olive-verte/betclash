<?php

declare(strict_types=1);

namespace App\Module\Core\Service;

use App\Module\Core\Domain\Exception\InvalidPhase;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Event\EventPhaseChanged;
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
 */
final readonly class ChangePhase
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
    ) {
    }

    /** Lancer la partie : la première phase du programme s'ouvre. */
    public function start(Event $event): void
    {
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

    private function announce(Event $event, ?Phase $previous, ?Phase $next): void
    {
        $this->bus->dispatch(new EventPhaseChanged(
            $event->getId(),
            $previous?->getId(),
            $next?->getId(),
        ));
    }
}
