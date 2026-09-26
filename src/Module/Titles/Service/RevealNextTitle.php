<?php

declare(strict_types=1);

namespace App\Module\Titles\Service;

use App\Module\Core\Entity\Event;
use App\Module\Titles\Entity\Title;
use App\Module\Titles\Event\TitleRevealed;
use App\Module\Titles\Repository\TitleRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Découvre le prochain titre devant la salle (MVP-24,
 * doc/03-flow-partie.md §8).
 *
 * Un appui découvre **un titre entier**, podium compris : le plan MVP coupe la
 * révélation place par place (doc/13-tickets.md §1, « sans chorégraphie »).
 *
 * Le desk poste la position qu'il croit venir. Un second appui sur la même
 * position ne fait rien — le desk est un écran tactile au milieu d'une fête, et
 * un double appui ne doit pas priver la salle d'un moment.
 */
final readonly class RevealNextTitle
{
    public function __construct(
        private TitleRepository $titles,
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
    ) {
    }

    /** @return bool vrai si un titre vient d'être découvert */
    public function __invoke(Event $event, int $position): bool
    {
        $title = null;

        // Le prochain titre à découvrir, et lui seul : la position postée dit
        // quel titre le desk **croyait** suivant, elle ne choisit pas dans le
        // programme. Un appui en retard tombe donc à côté, et rien ne permet
        // de décerner le champion absolu avant les quatre autres.
        foreach ($this->titles->ofEvent($event) as $candidate) {
            if (!$candidate->isRevealed()) {
                $title = $candidate;

                break;
            }
        }

        if (!$title instanceof Title || $title->getPosition() !== $position) {
            return false;
        }

        if (!$title->reveal(new \DateTimeImmutable())) {
            return false;
        }

        $this->entityManager->flush();

        $this->bus->dispatch(new TitleRevealed($event->getId(), $title->getId()));

        return true;
    }
}
