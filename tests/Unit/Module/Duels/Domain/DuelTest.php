<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Duels\Domain;

use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Duels\Domain\DuelSide;
use App\Module\Duels\Domain\DuelStatus;
use App\Module\Duels\Domain\Exception\InvalidDuel;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Entity\Round;
use App\Tests\Support\UsesTheEditionRules;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Ce qu'un duel accepte du greffier, et ce qu'il refuse (MVP-14,
 * doc/03-flow-partie.md §3).
 *
 * Les manches, le score et le passage à `settled` sont des invariants
 * d'entité : le desk ne peut pas les contourner en tapant deux fois, et le
 * service qui orchestre n'a pas à les vérifier lui-même.
 */
final class DuelTest extends TestCase
{
    use UsesTheEditionRules;

    /** Les deux joueurs du duel courant, gardés sous la main par `duel()`. */
    private Participant $alice;

    private Participant $bob;

    #[TestDox('La première manche démarre le duel')]
    public function testTheFirstLegStartsTheDuel(): void
    {
        $duel = $this->duel();

        self::assertSame(DuelStatus::Announced, $duel->getStatus());
        self::assertNull($duel->getStartedAt());

        $duel->start();

        self::assertSame(DuelStatus::Running, $duel->getStatus());
        self::assertNotNull($duel->getStartedAt());
    }

    #[TestDox('Chaque joueur du duel se signale pour lui-même (#185)')]
    public function testEachPlayerChecksInForThemselves(): void
    {
        $duel = $this->duel();

        $duel->checkIn($this->bob);

        self::assertTrue($duel->isReady($this->bob));
        self::assertFalse($duel->isReady($this->alice));
    }

    #[TestDox('Se signaler sur le duel des autres est refusé')]
    public function testCheckingInOnSomeoneElsesDuelIsRefused(): void
    {
        $duel = $this->duel();
        $chloe = $this->player($duel->getEvent(), 'Chloé');

        $this->expectException(InvalidDuel::class);
        $duel->checkIn($chloe);
    }

    #[TestDox('Un duel lancé ne prend plus de présence')]
    public function testAStartedDuelTakesNoMoreCheckIn(): void
    {
        $duel = $this->duel();
        $duel->start();

        $this->expectException(InvalidDuel::class);
        $duel->checkIn($this->alice);
    }

    #[TestDox('Un duel déjà démarré ne redémarre pas')]
    public function testAnAlreadyStartedDuelDoesNotStartAgain(): void
    {
        $duel = $this->duel();
        $duel->start();

        $this->expectException(InvalidDuel::class);

        $duel->start();
    }

    #[TestDox('Chaque manche numérote et compte pour son gagnant')]
    public function testEachLegIsNumberedAndCountsForItsWinner(): void
    {
        $duel = $this->duel();
        $duel->start();

        $first = $duel->recordLeg($this->alice);
        $second = $duel->recordLeg($this->bob);

        self::assertSame(1, $first->getNumber());
        self::assertSame(2, $second->getNumber());
        self::assertSame(1, $duel->getScoreA());
        self::assertSame(1, $duel->getScoreB());
        self::assertCount(2, $duel->getLegs());
    }

    #[TestDox("On ne saisit pas de manche sur un duel qui n'a pas démarré")]
    public function testNoLegIsRecordedOnADuelThatHasNotStarted(): void
    {
        $duel = $this->duel();

        $this->expectException(InvalidDuel::class);

        $duel->recordLeg($this->alice);
    }

    #[TestDox('Le duel est décidé quand un joueur atteint les manches gagnantes')]
    public function testTheDuelIsDecidedWhenAPlayerReachesTheWinningLegs(): void
    {
        $duel = $this->duel();
        $duel->start();

        $duel->recordLeg($this->alice);
        self::assertFalse($duel->isDecided());

        $duel->recordLeg($this->alice);
        self::assertTrue($duel->isDecided());
        self::assertSame($this->alice, $duel->getLeader());
    }

    #[TestDox('Le duel sait quelle manche serait la dernière')]
    public function testTheDuelKnowsWhichLegWouldBeTheLast(): void
    {
        $duel = $this->duel();
        $duel->start();

        self::assertFalse($duel->wouldDecide($this->alice));

        $duel->recordLeg($this->alice);

        self::assertTrue($duel->wouldDecide($this->alice));
        self::assertFalse($duel->wouldDecide($this->bob));
    }

    #[TestDox('Régler fige le vainqueur et le barème')]
    public function testSettlingFreezesTheWinnerAndTheScale(): void
    {
        $duel = $this->duel();
        $duel->start();
        $duel->recordLeg($this->bob);
        $duel->recordLeg($this->alice);
        $duel->recordLeg($this->bob);

        $duel->settle(1, 3);

        self::assertSame(DuelStatus::Settled, $duel->getStatus());
        self::assertSame($this->bob, $duel->getWinner());
        self::assertSame(1, $duel->getPointsA());
        self::assertSame(3, $duel->getPointsB());
        self::assertNotNull($duel->getSettledAt());
    }

    #[TestDox("Un duel qui n'est pas décidé ne se règle pas")]
    public function testADuelThatIsNotDecidedDoesNotSettle(): void
    {
        $duel = $this->duel();
        $duel->start();
        $duel->recordLeg($this->alice);

        $this->expectException(InvalidDuel::class);

        $duel->settle(4, 0);
    }

    #[TestDox('Un duel réglé ne prend plus de manche')]
    public function testASettledDuelTakesNoMoreLegs(): void
    {
        $duel = $this->settled();

        $this->expectException(InvalidDuel::class);

        $duel->recordLeg($this->alice);
    }

    #[TestDox('Annuler la dernière manche rend le score au coup précédent')]
    public function testUndoingTheLastLegGivesTheScoreBackToThePreviousMoment(): void
    {
        $duel = $this->duel();
        $duel->start();
        $duel->recordLeg($this->alice);
        $duel->recordLeg($this->bob);

        $undone = $duel->undoLastLeg();

        self::assertSame(2, $undone->getNumber());
        self::assertSame(1, $duel->getScoreA());
        self::assertSame(0, $duel->getScoreB());
        self::assertCount(1, $duel->getLegs());

        // La manche suivante reprend le numéro libéré : rien ne troue la série.
        self::assertSame(2, $duel->recordLeg($this->bob)->getNumber());
    }

    #[TestDox('Un duel sans manche saisie n\'a rien à annuler')]
    public function testADuelWithoutARecordedLegHasNothingToUndo(): void
    {
        $duel = $this->duel();
        $duel->start();

        $this->expectException(InvalidDuel::class);

        $duel->undoLastLeg();
    }

    #[TestDox("Un duel réglé ne s'annule pas manche par manche")]
    public function testASettledDuelIsNotUndoneLegByLeg(): void
    {
        $duel = $this->settled();

        $this->expectException(InvalidDuel::class);

        $duel->undoLastLeg();
    }

    #[TestDox("Une manche gagnée par un joueur qui n'est pas du duel est refusée")]
    public function testALegWonByAPlayerWhoIsNotInTheDuelIsRefused(): void
    {
        $duel = $this->duel();
        $duel->start();

        $this->expectException(InvalidDuel::class);

        $duel->recordLeg($this->player($duel->getEvent(), 'Chloé'));
    }

    #[TestDox('Un duel joker se saisit et se règle comme un autre')]
    public function testAJokerDuelIsRecordedAndSettledLikeAnyOther(): void
    {
        $duel = $this->jokerDuel();

        $duel->start();
        $duel->recordLeg($this->alice);
        $duel->recordLeg($this->alice);
        $duel->settle(4, 1);

        self::assertSame(DuelStatus::Settled, $duel->getStatus());
        self::assertSame($this->alice, $duel->getWinner());
    }

    #[TestDox('Le camp qui tient le joker ne marque aucun point')]
    public function testTheCampHoldingTheJokerScoresNoPoint(): void
    {
        $duel = $this->jokerDuel();

        $duel->start();
        $duel->recordLeg($this->alice);
        $duel->recordLeg($this->alice);
        $duel->settle(4, 1);

        // Le barème donne 1 point au perdant ; celui qui tient le joker n'a
        // rien à gagner ni à perdre (#135). Le joueur d'en face, lui, marque.
        self::assertSame(4, $duel->getPointsA());
        self::assertSame(0, $duel->getPointsB());
    }

    #[TestDox('Le joker qui gagne son duel ne marque toujours rien, et l\'autre garde ses points')]
    public function testAJokerWinningItsDuelStillScoresNothingAndTheOtherKeepsItsPoints(): void
    {
        $duel = $this->jokerDuel();

        $duel->start();
        $duel->recordLeg($this->bob);
        $duel->recordLeg($this->bob);
        $duel->settle(1, 4);

        self::assertSame($this->bob, $duel->getWinner());
        self::assertSame($this->bob, $duel->getJoker());
        self::assertSame(1, $duel->getPointsA());
        self::assertSame(0, $duel->getPointsB());
    }

    /** Alice, seule de son tour, face à Bob qui tient le joker. */
    private function jokerDuel(): Duel
    {
        $duel = $this->duel();

        return Duel::announce($duel->getRound(), $this->alice, $this->bob, Uuid::v7(), 2, 2, [], DuelSide::B);
    }

    private function settled(): Duel
    {
        $duel = $this->duel();
        $duel->start();
        $duel->recordLeg($this->alice);
        $duel->recordLeg($this->alice);
        $duel->settle(4, 0);

        return $duel;
    }

    private function duel(): Duel
    {
        $round = $this->round();
        $this->alice = $this->player($round->getEvent(), 'Alice');
        $this->bob = $this->player($round->getEvent(), 'Bob');

        return Duel::announce($round, $this->alice, $this->bob, Uuid::v7(), 1, 2);
    }

    private function round(): Round
    {
        $event = new Event('Olympiade', 'Édition 2', 'olympiade', 'Europe/Paris', new \DateTimeImmutable('2026-10-10'), new \DateTimeImmutable('2026-10-11'), JoinCode::fromString('KLMNPQ'), self::theEditionRules());
        $phase = new Phase($event, 1, PhaseKind::Duels, 'Duels');

        return Round::published($event, $phase, 1, Uuid::v7());
    }

    private function player(Event $event, string $nickname): Participant
    {
        return new Participant($event, Nickname::fromString($nickname), 'renard', ParticipantRole::Player);
    }
}
