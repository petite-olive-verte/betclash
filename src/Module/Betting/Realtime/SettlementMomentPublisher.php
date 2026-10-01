<?php

declare(strict_types=1);

namespace App\Module\Betting\Realtime;

use App\Module\Betting\Domain\BetStatus;
use App\Module\Betting\Entity\Bet;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Event\MarketSettled;
use App\Module\Betting\Event\MarketVoided;
use App\Module\Betting\Repository\BetRepository;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Betting\Service\MarketBoard;
use App\Module\Betting\Service\Wallet;
use App\Shared\Realtime\Publish;
use App\Shared\Realtime\Topic;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Le moment « +26 » (#186, artboard « Joueur · Moment +26 ») : quand un marché
 * sur lequel j'ai misé se règle, mon téléphone l'annonce en plein écran.
 *
 * Il part sur le **canal privé** de chaque parieur : son net et son solde ne
 * regardent que lui. Un téléphone fermé au moment du règlement ne le reçoit
 * pas, et ne le verra pas en rouvrant — son résultat est sur la page du
 * marché et sur « Moi ». Un marché annulé se dit aussi : la mise est rendue.
 */
final readonly class SettlementMomentPublisher
{
    public function __construct(
        private MarketRepository $markets,
        private BetRepository $bets,
        private MarketBoard $board,
        private Wallet $wallet,
        private Publish $publish,
    ) {
    }

    #[AsMessageHandler]
    public function onMarketSettled(MarketSettled $settled): void
    {
        $market = $this->markets->find($settled->marketId);

        if (!$market instanceof Market) {
            return;
        }

        // La cote de fermeture : celle que le règlement a payée (#162).
        $board = $this->board->of($market);

        foreach ($this->byBettor($this->bets->settled($market)) as $bets) {
            $camp = $bets[0]->getOutcome();
            $staked = \array_sum(\array_map(static fn (Bet $bet): int => $bet->getAmount(), $bets));
            $paid = \array_sum(\array_map(static fn (Bet $bet): int => $bet->getPayout() ?? 0, $bets));

            $this->push($bets[0], [
                'kind' => 'settled',
                'camp' => $camp->getLabel(),
                'odds' => $board->has($camp->getId()->toRfc4122()) ? $board->row($camp->getId()->toRfc4122())->decimal : null,
                'net' => $paid - $staked,
            ]);
        }
    }

    #[AsMessageHandler]
    public function onMarketVoided(MarketVoided $voided): void
    {
        $market = $this->markets->find($voided->marketId);

        if (!$market instanceof Market) {
            return;
        }

        $refunded = \array_values(\array_filter(
            $this->bets->placedOn([$market])[$market->getId()->toRfc4122()] ?? [],
            static fn (Bet $bet): bool => BetStatus::Refunded === $bet->getStatus(),
        ));

        foreach ($this->byBettor($refunded) as $bets) {
            $this->push($bets[0], [
                'kind' => 'voided',
                'camp' => $bets[0]->getOutcome()->getLabel(),
                'odds' => null,
                'net' => \array_sum(\array_map(static fn (Bet $bet): int => $bet->getAmount(), $bets)),
                'reason' => $voided->reason,
            ]);
        }
    }

    /**
     * @param array{kind: string, camp: string, odds: ?float, net: int, reason?: string} $moment
     */
    private function push(Bet $bet, array $moment): void
    {
        $bettor = $bet->getParticipant();

        $this->publish->stream(
            Topic::participant($bettor->getEvent()->getId(), $bettor->getId()),
            'realtime/_moment.html.twig',
            ['moment' => $moment + ['balance' => $this->wallet->balance($bettor)]],
        );
    }

    /**
     * Les mises d'un marché, groupées par parieur : un parieur n'y tient qu'un
     * camp (MVP-10b), et peut y avoir misé plusieurs fois.
     *
     * @param list<Bet> $bets
     *
     * @return array<string, non-empty-list<Bet>>
     */
    private function byBettor(array $bets): array
    {
        $grouped = [];

        foreach ($bets as $bet) {
            $grouped[$bet->getParticipant()->getId()->toRfc4122()][] = $bet;
        }

        return $grouped;
    }
}
