<?php

declare(strict_types=1);

namespace App\Module\Betting\Contract;

use App\Module\Betting\Domain\BetStatus;

/**
 * Une de mes mises, telle que la fiche « Moi » la relit (MVP-17, artboard
 * « Joueur · Moi » — « Réglé · 10 sur Bob @ 2,86 · +19 »).
 *
 * Le camp est nommé par le libellé figé à l'ouverture du marché : c'est sous
 * ce nom-là que la salle a parié, même si le joueur en change plus tard.
 *
 * Le `payout` est le gain **brut**, mise comprise, tel que le règlement l'a
 * figé ; il manque tant que la mise est en jeu.
 *
 * `odds` est la cote qui compte pour la ligne (#187) : la cote actuelle d'une
 * mise en jeu, la cote de fermeture d'une mise réglée. `potential` est ce que
 * rapporterait une mise en jeu si le marché fermait maintenant.
 */
final readonly class PlacedTicket
{
    public function __construct(
        public string $marketId,
        public string $side,
        public int $amount,
        public BetStatus $status,
        public ?int $payout,
        public float $oddsAtPlacement,
        public ?float $odds = null,
        public ?int $potential = null,
    ) {
    }

    /**
     * Ce que cette mise a rapporté, ou coûté, une fois réglée. Une mise encore
     * en jeu ne rend rien : ses jetons sont partis, le gain n'arrive qu'au
     * règlement (doc/06-paris-et-cotes.md §4).
     */
    public function net(): ?int
    {
        return match ($this->status) {
            BetStatus::Won => ($this->payout ?? 0) - $this->amount,
            BetStatus::Lost => -$this->amount,
            BetStatus::Withdrawn, BetStatus::Refunded => 0,
            BetStatus::Active => null,
        };
    }
}
