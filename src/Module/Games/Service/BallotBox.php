<?php

declare(strict_types=1);

namespace App\Module\Games\Service;

use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Games\Domain\VoteScope;
use App\Module\Games\Entity\Game;
use App\Module\Games\Entity\Vote;
use App\Module\Games\Repository\GameRepository;
use App\Module\Games\Repository\VoteRepository;

/**
 * L'urne d'un scrutin : ce qui y est soumis, et ce que j'y ai déjà mis
 * (MVP-23).
 *
 * Le scrutin porte sur le **catalogue retenu** des formats que sa portée
 * désigne. doc/03-flow-partie.md §2 dit « les jeux joués » : ni Duels ni
 * Teams n'expose le jeu d'un duel joué, et l'appariement puise dans ce même
 * catalogue — l'écart porte au plus sur un jeu resté sur l'étagère
 * (doc/11-decisions.md ADR-016).
 */
final readonly class BallotBox
{
    public function __construct(
        private GameRepository $games,
        private VoteRepository $votes,
    ) {
    }

    /**
     * Les jeux soumis à ce scrutin, dans l'ordre du catalogue.
     *
     * @return list<Game>
     */
    public function votableGames(Phase $phase): array
    {
        if (PhaseKind::Vote !== $phase->getKind()) {
            return [];
        }

        return $this->games->approvedIn($phase->getEvent(), VoteScope::ofPhase($phase->getSettings())->formats());
    }

    /**
     * Les jeux que ce votant peut classer : ceux du scrutin, moins le sien —
     * l'écran ne les propose pas, et `CastVote` les refuse (récit 3).
     *
     * @return list<Game>
     */
    public function votableGamesFor(Phase $phase, Participant $voter): array
    {
        return \array_values(\array_filter(
            $this->votableGames($phase),
            static fn (Game $game): bool => !$game->isOwnedBy($voter),
        ));
    }

    /**
     * Les jeux du scrutin que ce votant a apportés : l'écran les montre grisés,
     * « pas le tien » (#190, artboard « Joueur · Vote »), pour qu'il ne les
     * cherche pas.
     *
     * @return list<Game>
     */
    public function ownGamesIn(Phase $phase, Participant $voter): array
    {
        return \array_values(\array_filter(
            $this->votableGames($phase),
            static fn (Game $game): bool => $game->isOwnedBy($voter),
        ));
    }

    /**
     * Mon bulletin sur ce scrutin, du premier au troisième. Vide tant que je
     * n'ai pas voté.
     *
     * @return list<Game>
     */
    public function ballotOf(Phase $phase, Participant $voter): array
    {
        return \array_map(
            static fn (Vote $vote): Game => $vote->getGame(),
            $this->votes->ballotOf($phase, $voter),
        );
    }
}
