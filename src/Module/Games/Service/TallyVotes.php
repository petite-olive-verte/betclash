<?php

declare(strict_types=1);

namespace App\Module\Games\Service;

use App\Module\Core\Entity\Phase;
use App\Module\Games\Domain\GameBallots;
use App\Module\Games\Domain\TalliedGame;
use App\Module\Games\Domain\VoteTally;
use App\Module\Games\Entity\Game;
use App\Module\Games\Event\BestGameElected;
use App\Module\Games\Repository\VoteRepository;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Le dépouillement d'un scrutin (MVP-23, doc/03-flow-partie.md §7).
 *
 * Il lit les bulletins, compte, et annonce le vainqueur. Ce que l'annonce
 * déclenche — la prime au parrain — est l'affaire de Betting, qui écoute
 * (doc/01-architecture.md §3.4).
 *
 * **Rejouable** : le dépouillement ne pose rien en base, il relit et
 * réannonce. C'est la clé d'idempotence de la prime qui empêche le double
 * versement, pas une garde ici.
 */
final readonly class TallyVotes
{
    public function __construct(
        private VoteRepository $votes,
        private BallotBox $ballots,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(Phase $phase): void
    {
        $election = $this->elect($phase);

        if (null === $election) {
            return;
        }

        [$game, $elected] = $election;

        $this->bus->dispatch(new BestGameElected(
            $phase->getEvent()->getId(),
            $phase->getId(),
            $game->getId(),
            $game->getName(),
            $game->getSponsor()?->getId(),
            $elected->points,
        ));
    }

    /**
     * Le jeu élu et son total, ou rien si personne n'a voté. C'est aussi ce
     * que les écrans relisent pour annoncer le vainqueur : un seul calcul,
     * pour qu'on n'affiche pas un autre jeu que celui dont le parrain est payé.
     *
     * @return array{Game, TalliedGame}|null
     */
    public function elect(Phase $phase): ?array
    {
        $games = $this->ballots->votableGames($phase);
        $ranks = $this->votes->ranksOfPhase($phase);

        $elected = VoteTally::elected(\array_map(
            static fn (Game $game): GameBallots => new GameBallots(
                $game->getId()->toRfc4122(),
                $game->getName(),
                $ranks[$game->getId()->toRfc4122()] ?? [],
            ),
            $games,
        ));

        if (!$elected instanceof TalliedGame) {
            return null;
        }

        return [$this->gameOf($games, $elected->gameId), $elected];
    }

    /**
     * @param list<Game> $games
     */
    private function gameOf(array $games, string $gameId): Game
    {
        foreach ($games as $game) {
            if ($game->getId()->toRfc4122() === $gameId) {
                return $game;
            }
        }

        throw new \LogicException(\sprintf('Le jeu élu « %s » n\'est plus au scrutin.', $gameId));
    }
}
