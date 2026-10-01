<?php

declare(strict_types=1);

namespace App\Module\Games\Service;

use App\Module\Games\Domain\Exception\GameRefused;
use App\Module\Games\Domain\GameStatus;
use App\Module\Games\Entity\Game;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Le desk tranche une proposition de joueur (#191). Retenue, elle passe par
 * `ApproveGame` comme tout jeu qui entre : la fenêtre du catalogue, un jeu
 * par parrain, et la prime de validation. Refusée, elle sort sans bruit, et
 * le joueur peut proposer autre chose.
 */
final readonly class ReviewProposal
{
    public function __construct(
        private ApproveGame $approve,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function retain(Game $game): void
    {
        $this->refuseUnlessPending($game);

        ($this->approve)($game);
    }

    public function reject(Game $game): void
    {
        $this->refuseUnlessPending($game);

        $game->reject();
        $this->entityManager->flush();
    }

    private function refuseUnlessPending(Game $game): void
    {
        if (GameStatus::Proposed !== $game->getStatus()) {
            throw GameRefused::notPending($game->getName());
        }
    }
}
