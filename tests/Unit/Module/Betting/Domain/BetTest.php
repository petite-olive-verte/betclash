<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Betting\Domain;

use App\Module\Betting\Domain\BetStatus;
use App\Module\Betting\Domain\Exception\InvalidBet;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\OutcomeDraft;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\Bet;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Entity\Outcome;
use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Tests\Support\UsesTheEditionRules;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Les invariants d'une mise (doc/01-architecture.md §3.3). Le plafond, le
 * solde et l'interdiction de parier sur son duel appartiennent à `PlaceBet`
 * (MVP-10) : ici ne vivent que les gardes qu'une entité peut tenir seule.
 */
final class BetTest extends TestCase
{
    use UsesTheEditionRules;

    #[TestDox('Une mise naît active et retient sa cote indicative')]
    public function testABetIsBornActiveAndKeepsItsIndicativeOdds(): void
    {
        $bet = $this->bet(10);

        self::assertSame(BetStatus::Active, $bet->getStatus());
        self::assertSame(10, $bet->getAmount());
        self::assertSame(2.857, $bet->getOddsAtPlacement());
        self::assertNull($bet->getPayout());
    }

    #[TestDox("Une mise de zéro jeton n'existe pas")]
    public function testAZeroTokenBetDoesNotExist(): void
    {
        $this->expectException(InvalidBet::class);

        $this->bet(0);
    }

    #[TestDox('On ne mise plus sur un marché fermé')]
    public function testNoMoreBettingOnAClosedMarket(): void
    {
        $outcome = $this->outcome();
        $outcome->getMarket()->close();

        $this->expectException(InvalidBet::class);

        new Bet($outcome, $this->participant($outcome->getMarket()->getEvent()), 10, 1.0);
    }

    #[TestDox('On ne mise que dans sa propre partie')]
    public function testYouOnlyBetInYourOwnGame(): void
    {
        $outcome = $this->outcome();

        $this->expectException(InvalidBet::class);

        new Bet($outcome, $this->participant($this->event()), 10, 1.0);
    }

    #[TestDox('Un retrait rend les jetons et horodate son geste')]
    public function testAWithdrawalReturnsTheTokensAndStampsTheGesture(): void
    {
        $bet = $this->bet(10);
        $bet->withdraw();

        self::assertSame(BetStatus::Withdrawn, $bet->getStatus());
        self::assertNotNull($bet->getWithdrawnAt());
    }

    #[TestDox("Une mise ne quitte la cagnotte qu'une fois")]
    public function testABetLeavesThePoolOnlyOnce(): void
    {
        $bet = $this->bet(10);
        $bet->withdraw();

        $this->expectException(InvalidBet::class);

        $bet->refund();
    }

    #[TestDox('Un règlement rejoué ne recrédite rien')]
    public function testAReplayedSettlementCreditsNothing(): void
    {
        $bet = $this->bet(10);
        $bet->win(29);

        self::assertSame(29, $bet->getPayout());

        $this->expectException(InvalidBet::class);

        $bet->win(29);
    }

    #[TestDox('Un gain ne peut pas être inférieur à sa mise')]
    public function testAPayoutCannotBeLowerThanItsBet(): void
    {
        $this->expectException(InvalidBet::class);

        $this->bet(10)->win(9);
    }

    #[TestDox('Une mise perdante ne touche rien')]
    public function testALosingBetGetsNothing(): void
    {
        $bet = $this->bet(10);
        $bet->lose();

        self::assertSame(BetStatus::Lost, $bet->getStatus());
        self::assertSame(0, $bet->getPayout());
    }

    #[TestDox('Un remboursement rend la mise entière')]
    public function testARefundReturnsTheWholeBet(): void
    {
        $bet = $this->bet(10);
        $bet->refund();

        self::assertSame(BetStatus::Refunded, $bet->getStatus());
        self::assertNull($bet->getPayout());
    }

    #[TestDox('Une mise posée avant la fermeture pèse encore dans la cagnotte après elle')]
    public function testABetPlacedBeforeTheClosingStillWeighsInThePoolAfterIt(): void
    {
        $bet = $this->bet(10);

        self::assertTrue($bet->countsInPool());

        $bet->getMarket()->close();

        self::assertTrue($bet->countsInPool());
    }

    #[TestDox('Une mise retirée ne pèse plus dans la cagnotte')]
    public function testAWithdrawnBetNoLongerWeighsInThePool(): void
    {
        $bet = $this->bet(10);
        $bet->withdraw();

        self::assertFalse($bet->countsInPool());
    }

    private function bet(int $amount): Bet
    {
        $outcome = $this->outcome();

        return new Bet($outcome, $this->participant($outcome->getMarket()->getEvent()), $amount, 2.857);
    }

    private function outcome(): Outcome
    {
        $market = new Market(
            $this->event(),
            SubjectType::Duel,
            Uuid::v7(),
            MarketKind::Winner,
            0.20,
        );

        return new Outcome($market, OutcomeDraft::player('Bob', Uuid::v7()), 0);
    }

    private function participant(Event $event): Participant
    {
        return new Participant($event, Nickname::fromString('Chloé'), 'renard', ParticipantRole::Player);
    }

    private function event(): Event
    {
        return new Event('Olympiade', 'Édition 2', 'olympiade', 'Europe/Paris', new \DateTimeImmutable(), null, JoinCode::fromString('ABC234'), self::theEditionRules());
    }
}
