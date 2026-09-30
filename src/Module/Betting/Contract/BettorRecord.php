<?php

declare(strict_types=1);

namespace App\Module\Betting\Contract;

use App\Module\Betting\Domain\BetStatus;

/**
 * Le bilan d'un parieur, tel que le bloc « Cagnotte » de « Moi » le résume
 * (#187, artboard « Joueur · Moi » : « +26 plus gros gain », « 3/5 paris
 * gagnés »).
 *
 * Ne comptent que les mises réglées : une mise en jeu n'est encore ni gagnée
 * ni perdue, et une mise retirée ou remboursée n'a jamais été jouée.
 */
final readonly class BettorRecord
{
    private function __construct(
        /** Le plus gros net d'une mise gagnée, `null` tant qu'aucune n'a gagné. */
        public ?int $bestGain,
        public int $won,
        public int $settled,
    ) {
    }

    /**
     * @param list<PlacedTicket> $tickets
     */
    public static function of(array $tickets): self
    {
        $won = \array_values(\array_filter($tickets, static fn (PlacedTicket $ticket): bool => BetStatus::Won === $ticket->status));
        $lost = \array_filter($tickets, static fn (PlacedTicket $ticket): bool => BetStatus::Lost === $ticket->status);

        return new self(
            [] === $won ? null : \max(\array_map(static fn (PlacedTicket $ticket): int => $ticket->net() ?? 0, $won)),
            \count($won),
            \count($won) + \count($lost),
        );
    }
}
