<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Teams\Domain;

use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Teams\Domain\TeamMatchFocus;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamMatch;
use App\Tests\Support\UsesTheEditionRules;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Quel match d'équipe la salle regarde (MVP-22).
 *
 * Un seul match est élu pour tout le monde — le mur le projette, chaque
 * téléphone en tire « ton match » ou « tu es public ». Deux écrans, une règle,
 * sans quoi ils finiraient par ne pas parler du même match.
 *
 * L'ordre est celui de `Duels\Domain\MasterDuelFocus` : en cours, puis
 * annoncé, puis réglé. Ce qui change, ce sont les départages — un match d'équipe
 * n'a ni tour ni terrain, il a un `number`, qui est son ordre d'exécution
 * (doc/12-glossaire.md). Entre annoncés, le prochain à jouer ; entre réglés, le
 * dernier joué : les deux bouts du même ordre.
 *
 * Pure : elle ne lit que des matchs déjà chargés, et se vérifie sans base.
 */
final class TeamMatchFocusTest extends TestCase
{
    use UsesTheEditionRules;

    private Event $event;

    private Phase $phase;

    private Team $bleue;

    private Team $rouge;

    protected function setUp(): void
    {
        $this->event = new Event(
            'Olympiade de l\'adresse',
            'Édition 2',
            'olympiade-de-l-adresse',
            'Europe/Paris',
            new \DateTimeImmutable('2026-10-11 14:00:00'),
            null,
            JoinCode::fromString('ALPHA3'),
            self::theEditionRules(),
        );
        $this->phase = new Phase($this->event, 4, PhaseKind::TeamMatches, 'Matchs d\'équipe');
        $this->bleue = new Team($this->event, $this->captain('Alice'), 1);
        $this->rouge = new Team($this->event, $this->captain('Bob'), 2);
    }

    #[TestDox("Sans match, la salle n'a rien à regarder")]
    public function testWithoutAMatchTheRoomHasNothingToWatch(): void
    {
        self::assertNull(TeamMatchFocus::of([], null));
    }

    #[TestDox('Le match qui se joue passe devant celui qui est annoncé')]
    public function testTheRunningMatchComesBeforeTheAnnouncedOne(): void
    {
        $announced = $this->match(1);
        $running = $this->match(2);
        $running->start();

        self::assertSame($running, TeamMatchFocus::of([$announced, $running], null));
    }

    #[TestDox('Entre deux matchs annoncés, la salle attend le prochain à jouer')]
    public function testBetweenTwoAnnouncedMatchesTheRoomAwaitsTheNextToBePlayed(): void
    {
        $second = $this->match(2);
        $first = $this->match(1);

        self::assertSame($first, TeamMatchFocus::of([$second, $first], null));
    }

    #[TestDox('Un match annoncé passe devant un match réglé : la salle regarde ce qui vient')]
    public function testAnAnnouncedMatchComesBeforeASettledOne(): void
    {
        $settled = $this->settled(1);
        $announced = $this->match(2);

        self::assertSame($announced, TeamMatchFocus::of([$settled, $announced], null));
    }

    #[TestDox('Quand tout est joué, la salle reste sur le dernier verdict')]
    public function testWhenEverythingIsPlayedTheRoomStaysOnTheLastVerdict(): void
    {
        $first = $this->settled(1);
        $last = $this->settled(2);

        self::assertSame($last, TeamMatchFocus::of([$first, $last], null));
    }

    #[TestDox("Un match annulé n'est jamais élu")]
    public function testACancelledMatchIsNeverElected(): void
    {
        $cancelled = $this->match(1);
        $cancelled->cancel('Une équipe est incomplète.');
        $announced = $this->match(2);

        self::assertSame($announced, TeamMatchFocus::of([$cancelled, $announced], null));
        self::assertNull(TeamMatchFocus::of([$cancelled], null));
    }

    #[TestDox('Deux matchs démarrés en même temps sont départagés par leur ordre de passage')]
    public function testTwoMatchesStartedAtOnceAreSeparatedByTheirRunningOrder(): void
    {
        $second = $this->match(2);
        $second->start();
        $first = $this->match(1);
        $first->start();

        self::assertSame($first, TeamMatchFocus::of([$second, $first], null));
    }

    #[TestDox('Le verdict tenu garde la salle, même quand le match suivant est annoncé')]
    public function testTheHeldVerdictKeepsTheRoomEvenWhenTheNextMatchIsAnnounced(): void
    {
        $played = $this->settled(1);
        $next = $this->match(2);

        self::assertSame($played, TeamMatchFocus::of([$played, $next], $played->getId()));
    }

    #[TestDox("Une accroche sur un match annulé s'efface, et la règle élit à sa place")]
    public function testAHoldOnACancelledMatchFadesAndTheRuleElectsInstead(): void
    {
        $cancelled = $this->match(1);
        $cancelled->cancel('table renversée');
        $announced = $this->match(2);

        self::assertSame($announced, TeamMatchFocus::of([$cancelled, $announced], $cancelled->getId()));
    }

    #[TestDox("Une accroche sur un match qu'on ne trouve pas ne coince rien")]
    public function testAHoldOnAMatchThatIsNotThereBlocksNothing(): void
    {
        $announced = $this->match(1);

        self::assertSame($announced, TeamMatchFocus::of([$announced], Uuid::v7()));
    }

    #[TestDox('Deux matchs par ailleurs égaux sont élus dans le même ordre, quel que soit celui de la liste')]
    public function testTwoOtherwiseEqualMatchesAreElectedInTheSameOrderWhateverTheListSays(): void
    {
        $one = $this->match(1);
        $other = $this->match(1);

        self::assertSame(
            TeamMatchFocus::of([$one, $other], null),
            TeamMatchFocus::of([$other, $one], null),
        );
    }

    private function captain(string $nickname): Participant
    {
        return new Participant($this->event, Nickname::fromString($nickname), 'renard', ParticipantRole::Player);
    }

    private function match(int $number): TeamMatch
    {
        return new TeamMatch($this->phase, $number, $this->bleue, $this->rouge, Uuid::v7(), 2);
    }

    /** Un match joué jusqu'au bout, gagné par l'équipe Bleue. */
    private function settled(int $number): TeamMatch
    {
        $match = $this->match($number);
        $match->start();
        $match->recordLeg($this->bleue);
        $match->recordLeg($this->bleue);
        $match->settle();

        return $match;
    }
}
