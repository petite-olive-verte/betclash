<?php

declare(strict_types=1);

namespace App\Module\Betting\Contract;

use App\Module\Betting\Domain\MarketStatus;

/**
 * Le marché d'un duel, tel que l'écran maître le lit (MVP-18).
 *
 * Betting ne laisse sortir que ce qui s'affiche : des nombres déjà calculés,
 * jamais une entité ni un dépôt (doc/01-architecture.md §3.4).
 *
 * **Les camps sont vides dès que la cagnotte n'a plus de sens.** Une cagnotte
 * est la somme des mises encore posées ; au règlement toutes passent
 * `won`/`lost`, à l'annulation `refunded`, et il ne resterait que l'amorce de
 * la maison — recalculer rendrait « 2,00 / 2,00 » à la place de la cote de
 * fermeture, qui n'est stockée nulle part. Plutôt que de porter un chiffre
 * qu'un gabarit pourrait afficher par mégarde, l'instantané n'en porte aucun,
 * et raconte la fin autrement : le camp gagnant, ou le motif du
 * remboursement. C'est la colonne « Ce qui s'affiche » de
 * doc/06-paris-et-cotes.md §2.
 */
final readonly class MarketSnapshot
{
    /**
     * @param list<MarketCamp>  $camps      vides une fois le marché réglé ou annulé
     * @param list<MarketStake> $lastStakes les cinq dernières mises non retirées, de la plus récente à la plus ancienne
     */
    public function __construct(
        public string $marketId,
        public MarketStatus $status,
        public array $camps,
        public int $total,
        public ?string $winningCamp,
        public ?string $voidReason,
        public int $paidBettors,
        public int $paidTokens,
        public array $lastStakes,
    ) {
    }

    /**
     * Le marché est-il encore une affaire de cotes ? Ne pas confondre avec
     * `MarketCamp::hasOdds()`, qui dit d'un **camp** que quelqu'un le tient.
     */
    public function isPriced(): bool
    {
        return [] !== $this->camps;
    }
}
