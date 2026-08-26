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
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Les invariants d'une mise (doc/01-architecture.md §3.3). Le plafond, le
 * solde et l'interdiction de parier sur son duel appartiennent à `PlaceBet`
 * (MVP-10) : ici ne vivent que les gardes qu'une entité peut tenir seule.
 */
final class BetTest extends TestCase
{
    public function testUneMiseNaitActiveEtRetientSaCoteIndicative(): void
    {
        $mise = $this->mise(10);

        self::assertSame(BetStatus::Active, $mise->getStatus());
        self::assertSame(10, $mise->getAmount());
        self::assertSame(2.857, $mise->getOddsAtPlacement());
        self::assertNull($mise->getPayout());
    }

    public function testUneMiseDeZeroJetonNexistePas(): void
    {
        $this->expectException(InvalidBet::class);

        $this->mise(0);
    }

    public function testOnNeMisePlusSurUnMarcheFerme(): void
    {
        $camp = $this->camp();
        $camp->getMarket()->close();

        $this->expectException(InvalidBet::class);

        new Bet($camp, $this->participant($camp->getMarket()->getEvent()), 10, 1.0);
    }

    public function testOnNeMiseQueDansSaProprePartie(): void
    {
        $camp = $this->camp();

        $this->expectException(InvalidBet::class);

        new Bet($camp, $this->participant($this->evenement()), 10, 1.0);
    }

    public function testUnRetraitRendLesJetonsEtHorodateSonGeste(): void
    {
        $mise = $this->mise(10);
        $mise->withdraw();

        self::assertSame(BetStatus::Withdrawn, $mise->getStatus());
        self::assertNotNull($mise->getWithdrawnAt());
    }

    public function testUneMiseNeQuitteLaCagnotteQuUneFois(): void
    {
        $mise = $this->mise(10);
        $mise->withdraw();

        $this->expectException(InvalidBet::class);

        $mise->refund();
    }

    public function testUnReglementRejoueNeRecrediteRien(): void
    {
        $mise = $this->mise(10);
        $mise->win(29);

        self::assertSame(29, $mise->getPayout());

        $this->expectException(InvalidBet::class);

        $mise->win(29);
    }

    public function testUnGainNePeutPasEtreInferieurASaMise(): void
    {
        $this->expectException(InvalidBet::class);

        $this->mise(10)->win(9);
    }

    public function testUneMisePerdanteNeToucheRien(): void
    {
        $mise = $this->mise(10);
        $mise->lose();

        self::assertSame(BetStatus::Lost, $mise->getStatus());
        self::assertSame(0, $mise->getPayout());
    }

    public function testUnRemboursementRendLaMiseEntiere(): void
    {
        $mise = $this->mise(10);
        $mise->refund();

        self::assertSame(BetStatus::Refunded, $mise->getStatus());
        self::assertNull($mise->getPayout());
    }

    private function mise(int $montant): Bet
    {
        $camp = $this->camp();

        return new Bet($camp, $this->participant($camp->getMarket()->getEvent()), $montant, 2.857);
    }

    private function camp(): Outcome
    {
        $marche = new Market(
            $this->evenement(),
            SubjectType::Duel,
            Uuid::v7(),
            MarketKind::Winner,
            0.20,
        );

        return new Outcome($marche, OutcomeDraft::joueur('Bob', Uuid::v7()), 0);
    }

    private function participant(Event $evenement): Participant
    {
        return new Participant($evenement, Nickname::fromString('Chloé'), 'renard', ParticipantRole::Player);
    }

    private function evenement(): Event
    {
        return new Event('Olympiade', 'Édition 2', 'olympiade', 'Europe/Paris', new \DateTimeImmutable(), null, JoinCode::fromString('ABC234'));
    }
}
