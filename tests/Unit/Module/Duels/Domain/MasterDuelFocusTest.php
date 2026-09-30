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
use App\Module\Duels\Domain\MasterDuelFocus;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Entity\Round;
use App\Tests\Support\UsesTheEditionRules;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Quel duel prend le mur (MVP-18, artboard « Maître · Duel en cours »).
 *
 * C'est la sœur de `DuelFocus`, et elle ne dit pas la même chose : celle-là
 * regarde les duels d'**un joueur**, celle-ci ceux de **la salle**. Il faut
 * donc au mur un ordre **total** : quinze duels se jouent en même temps, et
 * l'écran ne doit pas clignoter entre deux d'entre eux à chaque publication.
 *
 * L'ordre de passage change de sens avec l'état : le prochain à jouer tant
 * qu'il reste à jouer, le dernier joué entre deux verdicts (ADR-030).
 *
 * Le mur peut être accroché à un duel — l'épingle du commissaire, ou le
 * verdict que le greffier vient de confirmer. La règle la respecte tant que
 * le duel reste projetable, et élit à sa place dès qu'il ne l'est plus, sans
 * qu'on ait à la défaire.
 *
 * L'éligibilité est dite **en positif** : annoncé, en cours, réglé. Seul
 * l'annulé en tombe ; un duel joker se projette comme un autre (ADR-027).
 *
 * Pure : elle ne lit que des duels déjà chargés, et se vérifie sans base.
 */
final class MasterDuelFocusTest extends TestCase
{
    use UsesTheEditionRules;

    private Event $event;

    private Phase $phase;

    private Participant $alice;

    private Participant $bob;

    protected function setUp(): void
    {
        $this->event = new Event(
            'Olympiade de l\'adresse',
            'Édition 2',
            'olympiade-de-l-adresse',
            'Europe/Paris',
            new \DateTimeImmutable('2026-10-10 10:00:00'),
            null,
            JoinCode::fromString('ALPHA3'),
            self::theEditionRules(),
        );
        $this->phase = new Phase($this->event, 1, PhaseKind::Duels, 'Duels');
        $this->alice = new Participant($this->event, Nickname::fromString('Alice'), 'renard', ParticipantRole::Player);
        $this->bob = new Participant($this->event, Nickname::fromString('Bob'), 'panda', ParticipantRole::Player);
    }

    #[TestDox("Sans duel, le mur n'a rien à suivre")]
    public function testWithoutADuelTheWallHasNothingToFollow(): void
    {
        self::assertNull(MasterDuelFocus::of([], null));
    }

    #[TestDox('Le duel qui se joue passe devant celui qui est annoncé')]
    public function testTheRunningDuelComesBeforeTheAnnouncedOne(): void
    {
        $announced = $this->duel(4, 1);
        $running = $this->duel(3, 2);
        $running->start();

        self::assertSame($running, MasterDuelFocus::of([$announced, $running], null));
    }

    #[TestDox('Un duel annoncé passe devant un verdict')]
    public function testAnAnnouncedDuelComesBeforeAVerdict(): void
    {
        $settled = $this->settled(2, 1);
        $announced = $this->duel(3, 2);

        self::assertSame($announced, MasterDuelFocus::of([$settled, $announced], null));
    }

    #[TestDox('Un duel joker se projette comme un autre : il a deux camps, un score et un marché')]
    public function testAJokerDuelIsProjectedLikeAnyOther(): void
    {
        $joker = $this->joker(3);

        self::assertSame($joker, MasterDuelFocus::of([$joker], null));
    }

    #[TestDox("Le verdict d'un duel joker se tient comme un autre")]
    public function testTheVerdictOfAJokerDuelIsHeldLikeAnyOther(): void
    {
        $joker = $this->joker(3);
        $joker->start();
        $joker->recordLeg($this->alice);
        $joker->recordLeg($this->alice);
        $joker->settle(4, 0);
        $next = $this->duel(3, 2);

        self::assertSame($joker, MasterDuelFocus::of([$joker, $next], $joker->getId()));
    }

    #[TestDox('À état égal, le tour le plus récent gagne')]
    public function testAtEqualStatusTheMostRecentRoundWins(): void
    {
        $early = $this->duel(2, 1);
        $late = $this->duel(5, 1);

        self::assertSame($late, MasterDuelFocus::of([$early, $late], null));
    }

    #[TestDox('À tour égal, l\'ordre de passage départage — et toujours dans le même sens')]
    public function testAtEqualRoundThePositionDecidesAndAlwaysTheSameWay(): void
    {
        $second = $this->duel(3, 2);
        $first = $this->duel(3, 1);
        $second->start();
        $first->start();

        // Quinze duels en cours sur le même tour : l'ordre de la liste ne doit
        // rien changer, sinon le mur saute d'un duel à l'autre à chaque
        // republication.
        self::assertSame($first, MasterDuelFocus::of([$second, $first], null));
        self::assertSame($first, MasterDuelFocus::of([$first, $second], null));
    }

    #[TestDox('Entre deux verdicts du même tour, le mur garde le dernier joué')]
    public function testBetweenTwoVerdictsOfTheSameRoundTheWallKeepsTheLastPlayed(): void
    {
        // Le tour est fini, il ne reste que des verdicts. Le glossaire promet
        // « le dernier verdict » : c'est le passage le plus avancé, et non le
        // premier de la file, qui raconte la fin du tour.
        $first = $this->settled(3, 1);
        $last = $this->settled(3, 4);

        self::assertSame($last, MasterDuelFocus::of([$first, $last], null));
        self::assertSame($last, MasterDuelFocus::of([$last, $first], null));
    }

    #[TestDox("À rang de passage égal, l'identifiant tranche : l'ordre reste total")]
    public function testAtEqualPositionTheIdentifierDecidesSoTheOrderStaysTotal(): void
    {
        // Deux duels que rien d'autre ne sépare — même état, même tour, même
        // rang de passage. Sans ce dernier départage, le mur sauterait de l'un
        // à l'autre au gré de l'ordre que la base rend.
        $first = $this->duel(3, 1);
        $second = $this->duel(3, 1);
        $earlier = $first->getId()->toRfc4122() < $second->getId()->toRfc4122() ? $first : $second;

        self::assertSame($earlier, MasterDuelFocus::of([$first, $second], null));
        self::assertSame($earlier, MasterDuelFocus::of([$second, $first], null));
    }

    #[TestDox('Le duel épinglé par le desk gagne, même si un autre se joue')]
    public function testThePinnedDuelWinsEvenIfAnotherIsRunning(): void
    {
        $running = $this->duel(3, 1);
        $running->start();
        $pinned = $this->duel(3, 9);

        self::assertSame($pinned, MasterDuelFocus::of([$running, $pinned], $pinned->getId()));
    }

    #[TestDox('Une épingle qui désigne un duel non projetable laisse la place')]
    public function testAPinOnAnUnprojectableDuelStepsAside(): void
    {
        $cancelled = $this->duel(3, 2);
        $cancelled->cancel('Terrain inondé', false);
        $running = $this->duel(3, 1);
        $running->start();

        self::assertSame($running, MasterDuelFocus::of([$running, $cancelled], $cancelled->getId()));
    }

    #[TestDox('Un verdict tenu puis annulé après règlement ne fige pas le mur')]
    public function testAHeldVerdictCancelledAfterSettlementDoesNotFreezeTheWall(): void
    {
        // Le cas du récit 15 : le greffier a confirmé, le mur tient le verdict,
        // puis le litige annule le duel. `cancelAfterSettlement()` est un autre
        // chemin que `cancel()`, et c'est celui-là que le verdict tenu emprunte.
        $held = $this->settled(3, 2);
        $held->cancelAfterSettlement('Manche rejouée à tort', false);
        $running = $this->duel(3, 1);
        $running->start();

        self::assertSame($running, MasterDuelFocus::of([$running, $held], $held->getId()));
    }

    #[TestDox("Une épingle qui ne désigne aucun duel connu n'empêche pas l'élection")]
    public function testAnUnknownPinDoesNotPreventTheElection(): void
    {
        $running = $this->duel(3, 1);
        $running->start();

        self::assertSame($running, MasterDuelFocus::of([$running], Uuid::v7()));
    }

    private function duel(int $round, int $position): Duel
    {
        return Duel::announce(
            $this->round($round),
            $this->alice,
            $this->bob,
            Uuid::v7(),
            $position,
            2,
        );
    }

    private function joker(int $round): Duel
    {
        return Duel::announce($this->round($round), $this->alice, $this->bob, Uuid::v7(), 1, 2, [], DuelSide::B);
    }

    private function round(int $number): Round
    {
        return new Round($this->event, $this->phase, $number, Uuid::v7());
    }

    private function settled(int $round, int $position): Duel
    {
        $duel = $this->duel($round, $position);
        $duel->start();
        $duel->recordLeg($this->alice);
        $duel->recordLeg($this->alice);
        $duel->settle(4, 0);

        return $duel;
    }
}
