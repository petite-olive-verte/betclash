<?php

declare(strict_types=1);

namespace App\Module\Duels\Contract;

use App\Module\Duels\Domain\DuelStatus;

/**
 * Une ligne de la grille du tour (MVP-17, doc/14-design-brief.md §7
 * « DuelCard »).
 *
 * Elle n'est **pas orientée** : la grille montre la salle, pas mon duel — les
 * deux camps y sont à égalité, et le lecteur s'y reconnaît par son pseudo.
 * C'est ce qui la sépare de `PlayerDuel`, tourné du côté de qui le lit.
 *
 * Le jeu n'y est pas : il appartient au tour depuis #99, et le bloc de la
 * grille le nomme une fois pour tous ses duels. Ce que la carte porte, c'est le
 * rang du duel dans la file — « Passage 3 ».
 *
 * Le marché n'y est pas non plus : sa localisation appartient à Betting, et
 * l'écran compose les deux (doc/01-architecture.md §3.4).
 */
final readonly class GridDuel
{
    public function __construct(
        public string $duelId,
        public DuelStatus $status,
        public string $playerA,
        public string $avatarA,
        public ?string $playerB,
        public ?string $avatarB,
        public ?int $position,
        public int $scoreA,
        public int $scoreB,
    ) {
    }

    /** Un exempt n'a pas d'adversaire : ni score à montrer, ni marché où miser. */
    public function isBye(): bool
    {
        return DuelStatus::Bye === $this->status;
    }

    /** Le score n'a de sens qu'une fois la première manche jouée. */
    public function hasScore(): bool
    {
        return \in_array($this->status, [DuelStatus::Running, DuelStatus::Settled], true);
    }
}
