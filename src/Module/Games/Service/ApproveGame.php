<?php

declare(strict_types=1);

namespace App\Module\Games\Service;

use App\Module\Games\Domain\GameStatus;
use App\Module\Games\Entity\Game;
use App\Module\Games\Event\GameApproved;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Retenir un jeu au catalogue (MVP-23, doc/03-flow-partie.md §7).
 *
 * Celui qui l'a proposé en devient le parrain — `Game::approve()` recopie
 * l'un dans l'autre, comme doc/02-base-de-donnees.md §7 le prescrit. Ce que
 * la validation vaut en jetons est l'affaire de Betting, qui écoute
 * l'annonce : Games ne touche pas au livre de comptes
 * (doc/01-architecture.md §3.4).
 *
 * Rejouable : un jeu déjà retenu n'est pas revalidé, mais l'annonce repart —
 * c'est la clé d'idempotence de la prime qui empêche le second versement, et
 * elle seule.
 */
final readonly class ApproveGame
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(Game $game): void
    {
        if (GameStatus::Approved !== $game->getStatus()) {
            $game->approve();
            $this->entityManager->flush();
        }

        $this->bus->dispatch(new GameApproved(
            $game->getEvent()->getId(),
            $game->getId(),
            $game->getName(),
            $game->getSponsor()?->getId(),
        ));
    }
}
