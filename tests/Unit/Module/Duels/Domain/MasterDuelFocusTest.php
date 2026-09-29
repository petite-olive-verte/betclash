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
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Quel duel prend le mur (MVP-18, artboard « Maître · Duel en cours »).
 *
 * C'est la sœur de `DuelFocus`, et elle ne dit pas la même chose : celle-là
 * regarde les duels d'**un joueur**, celle-ci ceux de **la salle**. Le mur
 * n'a donc pas les mêmes exclusions — un joker ne se projette pas, faute
 * d'adversaire, de score et de marché — et il lui faut un ordre **total** :
 * quinze duels se jouent en même temps, et l'écran ne doit pas clignoter
 * entre deux d'entre eux à chaque publication.
 *
 * Le desk peut épingler un duel. La règle le respecte tant qu'il reste
 * projetable, et élit à sa place dès qu'il ne l'est plus — sans qu'on ait à
 * défaire l'épingle.
 *
 * L'éligibilité est dite **en positif** : annoncé, en cours, réglé. Le joker
 * et l'annulé en tombent par la même règle, ce qui permet de vérifier le
 * mécanisme sur le joker — le seul des deux qu'on sache construire tant que
 * l'annulation d'un duel n'existe pas (MVP-19).
 *
 * Pure : elle ne lit que des duels déjà chargés, et se vérifie sans base.
 */
final class MasterDuelFocusTest extends TestCase
{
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
