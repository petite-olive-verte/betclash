<?php

declare(strict_types=1);

namespace App\Module\Games\Service;

use App\Module\Core\Entity\Participant;
use App\Module\Games\Domain\Exception\GameRefused;
use App\Module\Games\Domain\GameStatus;
use App\Module\Games\Entity\Game;
use App\Module\Games\Repository\GameRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Un joueur propose son jeu depuis son téléphone (#191, artboard « Joueur ·
 * Jeux »). Le jeu naît `proposed`, le joueur en est le proposeur ; c'est le
 * desk qui le retient — et le joueur en devient le parrain — ou le refuse.
 *
 * Les règles de l'ajout au desk tiennent toutes (`AddGame::build()`), plus
 * deux : la partie doit laisser les joueurs proposer (#173), et un joueur
 * n'amène qu'un jeu (#161) — une proposition refusée ou retirée lui rend la
 * main.
 */
final readonly class ProposeGame
{
    public function __construct(
        private AddGame $add,
        private GameRepository $games,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param array{name: string, material: string, rules: string, win: string, format: string, duration: string} $draft
     *
     * @throws GameRefused
     */
    public function __invoke(Participant $player, array $draft): Game
    {
        $event = $player->getEvent();

        if (!AddGame::playersBringGames($event)) {
            throw GameRefused::proposalsClosed();
        }

        $previous = $this->games->proposalOf($event, $player);

        if ($previous instanceof Game && \in_array($previous->getStatus(), [GameStatus::Proposed, GameStatus::Approved], true)) {
            throw GameRefused::alreadyProposed($previous->getName());
        }

        $brought = $this->games->broughtBy($event, $player);

        if ($brought instanceof Game) {
            throw GameRefused::alreadyProposed($brought->getName());
        }

        $game = $this->add->build($event, $draft, $player);
        $this->entityManager->flush();

        return $game;
    }
}
