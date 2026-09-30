<?php

declare(strict_types=1);

namespace App\Module\Betting\Service;

use App\Module\Betting\Contract\MarketCamp;
use App\Module\Betting\Contract\MarketSnapshot;
use App\Module\Betting\Contract\MarketStake;
use App\Module\Betting\Domain\BetStatus;
use App\Module\Betting\Domain\BoardRow;
use App\Module\Betting\Domain\MarketStatus;
use App\Module\Betting\Entity\Bet;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Repository\BetRepository;

/**
 * L'état d'un marché tel qu'il s'affiche, aplati pour sortir de Betting
 * (MVP-18).
 *
 * Un seul endroit le construit : l'écran maître au chargement, et le publieur
 * qui repousse les cotes à chaque mise. Les deux doivent montrer exactement la
 * même chose, sinon un mur resté ouvert et un mur qui recharge n'affichent pas
 * la même cote — c'est la raison d'être de `MarketBoard`, et c'en est
 * l'étage au-dessus.
 */
final readonly class MarketSnapshots
{
    /** Ce que le bandeau de l'écran maître montre du marché (doc/13-tickets.md §1). */
    private const int LAST_STAKES = 5;

    public function __construct(
        private BetRepository $bets,
        private MarketBoard $board,
    ) {
    }

    public function of(Market $market): MarketSnapshot
    {
        return $this->build($market, $this->bets->placedOn([$market])[$market->getId()->toRfc4122()] ?? []);
    }

    /**
     * Les instantanés de plusieurs marchés, en une requête de mises : la
     * grille du mur en projette une vingtaine.
     *
     * @param array<string, Market> $markets
     *
     * @return array<string, MarketSnapshot> mêmes clés que l'entrée
     */
    public function ofAll(array $markets): array
    {
        $stakes = $this->bets->placedOn(\array_values($markets));

        return \array_map(
            fn (Market $market): MarketSnapshot => $this->build(
                $market,
                $stakes[$market->getId()->toRfc4122()] ?? [],
            ),
            $markets,
        );
    }

    /**
     * @param list<Bet> $stakes de la plus récente à la plus ancienne, retraits exclus
     */
    private function build(Market $market, array $stakes): MarketSnapshot
    {
        $paid = \array_filter($stakes, static fn (Bet $bet): bool => BetStatus::Won === $bet->getStatus());
        // Le tableau des cotes se lit une fois : chaque lecture somme les
        // mises et les amorces, et le mur en projette une vingtaine.
        $board = $this->stillAboutOdds($market) ? $this->board->of($market) : null;

        return new MarketSnapshot(
            $market->getId()->toRfc4122(),
            $market->getStatus(),
            null === $board ? [] : \array_map(
                static fn (BoardRow $row): MarketCamp => new MarketCamp(
                    $row->outcomeId,
                    $row->label,
                    $row->pool,
                    $row->decimal,
                    $row->percent(),
                ),
                $board->rows,
            ),
            $board->total ?? 0,
            $market->getWinningOutcome()?->getLabel(),
            $market->getVoidReason(),
            \count($paid),
            \array_sum(\array_map(static fn (Bet $bet): int => $bet->getPayout() ?? 0, $paid)),
            \array_map(
                static fn (Bet $bet): MarketStake => new MarketStake(
                    $bet->getParticipant()->getNickname(),
                    $bet->getParticipant()->getAvatar(),
                    $bet->getOutcome()->getLabel(),
                    $bet->getAmount(),
                    $bet->getPlacedAt(),
                ),
                \array_slice($stakes, 0, self::LAST_STAKES),
            ),
        );
    }

    /**
     * Un marché est-il encore une affaire de cotes ?
     *
     * Une cagnotte est la somme des mises encore posées ; réglé ou annulé, il
     * n'en reste que l'amorce de la maison, et la recalculer rendrait une cote
     * inventée là où la cote de fermeture n'est stockée nulle part.
     * L'instantané raconte alors la fin par son vainqueur ou son motif
     * (doc/06-paris-et-cotes.md §2).
     */
    private function stillAboutOdds(Market $market): bool
    {
        return \in_array($market->getStatus(), [MarketStatus::Open, MarketStatus::Closed], true);
    }
}
