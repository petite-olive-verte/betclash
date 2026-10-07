<?php

declare(strict_types=1);

namespace App\Module\Titles\Contract;

/**
 * Une ligne du classement total, celui du Champion absolu (doc/03-flow-partie.md
 * §8), telle que les autres modules la lisent (#138).
 *
 * Les quatre rangs sont ceux que la somme additionne, déjà projetés sur les
 * joueurs : `bettors` n'est donc pas forcément le rang que montre le tableau
 * des paris, où les spectateurs prennent aussi leur place. `team` est le rang
 * de l'équipe du joueur, jamais re-rangé.
 *
 * Les quatre scores disent d'où vient chaque rang (#256) : les points de duel,
 * les points de l'équipe, le net en jetons, les points de vote. `null` quand
 * le joueur manque à ce classement — son rang est alors la place attribuée,
 * le dernier rang plus un, et il n'a pas de score à montrer.
 */
final readonly class RankedSum
{
    public function __construct(
        public string $participantId,
        public string $nickname,
        public string $avatar,
        public int $rank,
        public int $total,
        public int $duels,
        public int $team,
        public int $bettors,
        public int $creators,
        public int $duelPoints,
        public ?int $teamPoints,
        public ?int $bettorNet,
        public ?int $creatorPoints,
    ) {
    }
}
