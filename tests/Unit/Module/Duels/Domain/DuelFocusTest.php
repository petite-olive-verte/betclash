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
use App\Module\Duels\Domain\DuelFocus;
use App\Module\Duels\Domain\DuelSide;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Entity\Round;
use App\Tests\Support\UsesTheEditionRules;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Quel duel prend l'écran du joueur (MVP-16, doc/04-flow-utilisateurs.md §3.2).
 *
 * La règle est pure : elle ne lit que des duels déjà chargés, et c'est ce qui
 * permet de la vérifier sans base. Elle a de quoi trancher, parce qu'un joueur
 * a rarement un seul duel à son nom : deux vagues peuvent se chevaucher
 * (doc/03-flow-partie.md §4), et le verdict du tour précédent reste affiché
 * tant que le suivant n'est pas publié.
 *
 * Le duel annulé n'y figure pas : l'annulation arrive avec MVP-19, et c'est le
 * dépôt qui l'écarte de la liste.
 */
final class DuelFocusTest extends TestCase
{
    use UsesTheEditionRules;

    private Event $event;

    private Phase $phase;

    private Participant $alice;

    private Participant $bob;

    private Participant $chloe;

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
        $this->chloe = new Participant($this->event, Nickname::fromString('Chloé'), 'lynx', ParticipantRole::Player);
    }

    #[TestDox("Sans duel, rien ne prend l'écran")]
    public function testWithoutADuelNothingTakesTheScreen(): void
    {
        self::assertNull(DuelFocus::of([], $this->alice));
    }

    #[TestDox('Le duel qui se joue passe devant celui qui est annoncé')]
    public function testTheRunningDuelComesBeforeTheAnnouncedOne(): void
    {
        $announced = $this->duel(4);
        $running = $this->duel(3);
        $running->start();

        // Le joueur est debout à la table du tour 3 : c'est ce duel-là qui le
        // regarde, même si le tour 4 est déjà publié.
        self::assertSame($running, DuelFocus::of([$announced, $running], $this->alice));
    }

    #[TestDox('Un duel annoncé passe devant un verdict')]
    public function testAnAnnouncedDuelComesBeforeAVerdict(): void
    {
        $settled = $this->settled(2);
        $announced = $this->duel(4);

        self::assertSame($announced, DuelFocus::of([$settled, $announced], $this->alice));
    }

    #[TestDox('Le duel du joueur passe devant celui qu\'il tient en joker')]
    public function testThePlayersOwnDuelComesBeforeTheOneHeHoldsAsJoker(): void
    {
        // Bob joue deux duels ce tour-ci : le sien, et celui qu'il tient en
        // joker face à Alice (#135). Seul le sien compte pour lui, c'est donc
        // lui qui prend son écran.
        $round = $this->round(3);
        $held = Duel::announce($round, $this->alice, $this->bob, Uuid::v7(), 1, 2, [], DuelSide::B);
        $his = Duel::announce($round, $this->bob, $this->chloe, Uuid::v7(), 2, 2);

        self::assertSame($his, DuelFocus::of([$held, $his], $this->bob));
        // Pour Alice, ce duel joker est son duel à elle : rien ne le déclasse.
        self::assertSame($held, DuelFocus::of([$held], $this->alice));
    }

    #[TestDox("Le dernier verdict reste à l'écran tant qu'aucun tour n'est publié")]
    public function testTheLastVerdictStaysOnScreenUntilARoundIsPublished(): void
    {
        $first = $this->settled(1);
        $second = $this->settled(2);

        self::assertSame($second, DuelFocus::of([$first, $second], $this->alice));
    }

    #[TestDox('À état égal, le tour le plus récent gagne')]
    public function testAtEqualStatusTheMostRecentRoundWins(): void
    {
        $early = $this->duel(2);
        $late = $this->duel(5);

        self::assertSame($late, DuelFocus::of([$late, $early], $this->alice));
    }

    private function duel(int $round): Duel
    {
        return Duel::announce(
            $this->round($round),
            $this->alice,
            $this->bob,
            Uuid::v7(),
            1,
            2,
        );
    }

    private function round(int $number): Round
    {
        return new Round($this->event, $this->phase, $number, Uuid::v7());
    }

    private function settled(int $round): Duel
    {
        $duel = $this->duel($round);
        $duel->start();
        $duel->recordLeg($this->alice);
        $duel->recordLeg($this->alice);
        $duel->settle(4, 0);

        return $duel;
    }
}
