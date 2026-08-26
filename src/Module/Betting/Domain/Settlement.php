<?php

declare(strict_types=1);

namespace App\Module\Betting\Domain;

use App\Module\Betting\Domain\Exception\InvalidSettlement;

/**
 * Le règlement d'un marché (doc/06-paris-et-cotes.md §4).
 *
 * À la fermeture, la cagnotte entière revient aux parieurs du camp gagnant, au
 * prorata de leurs mises, arrondie **au jeton supérieur** : la somme versée
 * peut dépasser la cagnotte de quelques jetons, et c'est la maison qui les
 * ajoute. Le joueur n'absorbe jamais un centime d'arrondi.
 *
 * Calcul pur : il ne connaît ni le livre de comptes ni la base. Il dit qui
 * touche quoi ; c'est le service `SettleMarket` qui en tirera les écritures.
 */
final readonly class Settlement
{
    /**
     * @param array<string, int> $payouts      betId => gain brut, mise comprise ; les perdantes n'y figurent pas
     * @param list<string>       $losingBetIds les mises qui ne touchent rien
     * @param int                $pot          la cagnotte du marché, maison comprise
     */
    private function __construct(
        public array $payouts,
        public array $losingBetIds,
        public int $pot,
    ) {
    }

    /**
     * @param list<PlacedBet> $bets les mises actives du marché, tous camps confondus
     */
    public static function compute(Odds $final, string $winningOutcome, array $bets): self
    {
        if (!\in_array($winningOutcome, $final->outcomes(), true)) {
            throw new InvalidSettlement(\sprintf('Le camp gagnant « %s » n\'appartient pas à ce marché.', $winningOutcome));
        }

        $payouts = [];
        $losingBetIds = [];
        $misePar = [];

        foreach ($bets as $bet) {
            if (!\in_array($bet->outcomeId, $final->outcomes(), true)) {
                throw new InvalidSettlement(\sprintf('La mise « %s » porte sur un camp étranger au marché : « %s ».', $bet->id, $bet->outcomeId));
            }

            if (isset($payouts[$bet->id]) || \in_array($bet->id, $losingBetIds, true)) {
                throw new InvalidSettlement(\sprintf('Deux mises portent le même identifiant : « %s ».', $bet->id));
            }

            $misePar[$bet->outcomeId] = ($misePar[$bet->outcomeId] ?? 0) + $bet->amount;

            if ($bet->outcomeId === $winningOutcome) {
                $payouts[$bet->id] = $final->payout($winningOutcome, $bet->amount);
            } else {
                $losingBetIds[] = $bet->id;
            }
        }

        // Les cotes et les mises doivent parler du même marché : une cagnotte
        // plus petite que les mises qu'elle contient trahirait une lecture
        // incohérente, et gonflerait tous les gains.
        foreach ($misePar as $outcomeId => $mise) {
            if ($mise > $final->pool($outcomeId)) {
                throw new InvalidSettlement(\sprintf('Les mises sur « %s » (%d) dépassent sa cagnotte (%d).', $outcomeId, $mise, $final->pool($outcomeId)));
            }
        }

        return new self($payouts, $losingBetIds, $final->total());
    }

    /** Le gain d'une mise : zéro si elle a perdu, ou si elle n'est pas de ce règlement. */
    public function payoutFor(string $betId): int
    {
        return $this->payouts[$betId] ?? 0;
    }

    /** Ce qui sort de la caisse en tout. */
    public function totalPaid(): int
    {
        return \array_sum($this->payouts);
    }

    /**
     * Ce que la maison ajoute pour couvrir les arrondis : au plus un jeton par
     * mise gagnante. Donne l'écriture `house_rounding`, en négatif.
     */
    public function houseRounding(): int
    {
        return \max(0, $this->totalPaid() - $this->pot);
    }

    /**
     * Personne n'y croyait : le camp gagnant ne portait que l'amorce de la
     * maison, aucune mise ne touche. La cagnotte reste à la maison, qui n'a pas
     * de solde à tenir — ses écritures sont des faits, pas un compte.
     */
    public function nobodyBelievedIt(): bool
    {
        return [] === $this->payouts;
    }
}
