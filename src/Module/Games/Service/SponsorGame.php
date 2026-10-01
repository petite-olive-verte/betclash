<?php

declare(strict_types=1);

namespace App\Module\Games\Service;

use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Games\Domain\Exception\GameRefused;
use App\Module\Games\Domain\GameStatus;
use App\Module\Games\Entity\Game;
use App\Module\Games\Event\GameApproved;
use App\Module\Games\Repository\GameRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Associer un joueur à un jeu déjà au catalogue (#231).
 *
 * L'organisateur saisit ses jeux dans l'assistant avant que personne n'ait
 * rejoint la partie : ils entrent sans parrain, et leurs voix au vote du
 * meilleur jeu n'iraient à personne. Au desk, une fois le lobby rempli, on dit
 * à qui est chaque jeu.
 *
 * Les mêmes gardes que l'ajout avec parrain (`AddGame`), pour que le geste ne
 * permette rien que l'ajout refuse : la fenêtre du catalogue, une partie avec
 * vote, un parrain du lobby, un jeu par joueur. Et la même annonce : c'est
 * Betting qui paie la prime, une fois par jeu.
 *
 * Un jeu qui a son parrain n'en change pas — sa prime est versée, et le livre
 * ne se reprend pas.
 */
final readonly class SponsorGame
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private GameRepository $games,
        private ParticipantRepository $participants,
        private CatalogueWindow $window,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(Game $game, string $sponsorId): void
    {
        $event = $game->getEvent();

        $this->window->refuseUnlessOpenFor($event, $game->getFormat());

        if (GameStatus::Approved !== $game->getStatus()) {
            throw GameRefused::unknownGame();
        }

        if (!AddGame::playersBringGames($event)) {
            throw GameRefused::noSponsorWithoutVote();
        }

        $current = $game->getSponsor();

        if ($current instanceof Participant) {
            throw GameRefused::alreadySponsored($game->getName(), $current->getNickname());
        }

        if ('' === $sponsorId) {
            throw GameRefused::sponsorMissing();
        }

        $sponsor = $this->inLobby($game, $sponsorId);
        $brought = $this->games->broughtBy($event, $sponsor);

        if ($brought instanceof Game) {
            throw GameRefused::sponsorAlreadyBrings($sponsor->getNickname(), $brought->getName());
        }

        $game->bringBy($sponsor);
        $this->entityManager->flush();

        $this->bus->dispatch(new GameApproved($event->getId(), $game->getId(), $game->getName(), $sponsor->getId()));
    }

    /** Le lobby et non les joueurs : un spectateur peut parrainer, un forfait non. */
    private function inLobby(Game $game, string $id): Participant
    {
        foreach ($this->participants->lobby($game->getEvent()) as $candidate) {
            if ($candidate->getId()->toRfc4122() === $id) {
                return $candidate;
            }
        }

        throw GameRefused::unknownSponsor();
    }
}
