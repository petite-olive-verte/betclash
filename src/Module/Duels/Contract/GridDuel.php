<?php

declare(strict_types=1);

namespace App\Module\Duels\Contract;

use App\Module\Duels\Domain\DuelStatus;

/**
 * Une ligne de la grille du tour (MVP-17, doc/14-design-brief.md §7
 * « DuelCard »).
 *
 * Elle n'est **pas orientée** : la grille montre la salle, pas mon duel — les
 * deux camps y sont à égalité. C'est ce qui la sépare de `PlayerDuel`, tourné du
 * côté de qui le lit.
 *
 * Elle porte l'identifiant de ses deux camps, et `involves()` répond « ce duel
 * implique-t-il ce participant ? » sans privilégier l'un des deux. C'est ce qui
 * permet à la grille de ne pas proposer de parier sur son propre duel (#95) en
 * restant non orientée : le contrat ignore qui le lit, c'est la vue qui
 * s'oriente. Le pseudo ne servirait pas — ce n'est pas une identité.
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
        public string $playerAId,
        public string $playerA,
        public string $avatarA,
        public ?string $playerBId,
        public ?string $playerB,
        public ?string $avatarB,
        public ?int $position,
        public int $scoreA,
        public int $scoreB,
        /** Le camp qui tient le joker, nul pour un duel ordinaire (#135). */
        public ?string $jokerId = null,
    ) {
    }

    /**
     * Ce duel met-il ce participant sur le terrain ? La question est symétrique
     * — les deux camps à égalité — et c'est la vue qui s'en sert pour ne pas
     * inviter un joueur à parier sur lui-même (doc/06-paris-et-cotes.md §5).
     *
     * Elle décide d'un libellé, jamais d'une permission : le refus de la mise
     * reste celui de Betting.
     */
    public function involves(string $participantId): bool
    {
        return $participantId === $this->playerAId || $participantId === $this->playerBId;
    }

    /** Un des deux camps tient-il le joker ? */
    public function isJoker(): bool
    {
        return null !== $this->jokerId;
    }

    /** Ce camp-là est-il celui qui tient le joker ? La grille le dit à côté du pseudo. */
    public function holdsJoker(?string $participantId): bool
    {
        return null !== $this->jokerId && $participantId === $this->jokerId;
    }

    /** Le score n'a de sens qu'une fois la première manche jouée. */
    public function hasScore(): bool
    {
        return \in_array($this->status, [DuelStatus::Running, DuelStatus::Settled], true);
    }
}
