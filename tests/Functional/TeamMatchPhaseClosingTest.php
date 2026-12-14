<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\MarketStatus;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Entity\Outcome;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\LedgerEntryRepository;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Betting\Service\PlaceBet;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Event\ParticipantJoined;
use App\Module\Core\Service\ChangePhase;
use App\Module\Teams\Domain\TeamMatchStatus;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Entity\TeamMember;
use App\Module\Teams\Repository\TeamMatchRepository;
use App\Module\Teams\Repository\TeamRepository;
use App\Tests\Support\PublishesTeamRounds;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Ce que la clôture de la phase du dimanche emporte (MVP-21,
 * doc/03-flow-partie.md §2).
 *
 * C'est le trou le plus coûteux qu'un ticket sur les matchs d'équipe puisse
 * laisser : sans ce chemin, six marchés resteraient `open` jusqu'à
 * l'archivage, avec les mises de la salle dedans et l'amorce de la maison
 * débitée. La cascade passe par les matchs, comme celle du samedi passe par
 * les duels — un marché ne connaît pas les phases, il connaît son sujet.
 */
final class TeamMatchPhaseClosingTest extends KernelTestCase
{
    use PublishesTeamRounds;

    private Event $event;

    /** @var array<string, Participant> */
    private array $players = [];

    protected function setUp(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        foreach (LedgerGuard::install() as $sql) {
            $entityManager->getConnection()->executeStatement($sql);
        }

        $this->event = self::getContainer()->get(OlympiadeFixtures::class)->load();

        $this->composes(['Alice', 'Malo'], ['Zoé', 'Lina']);
        $this->player('Sonia');

        $this->reachesTheTeamMatchesPhase();
    }

    #[TestDox('Fermer la phase annule les matchs qui ne se joueront pas')]
    public function testClosingThePhaseCancelsTheMatchesThatWillNotBePlayed(): void
    {
        $this->reachesAndLeavesTheTeamMatchesPhase();

        self::assertSame(TeamMatchStatus::Cancelled, $this->matchOfTheDay()->getStatus());
        self::assertStringContainsString('ne se jouera pas', $this->matchOfTheDay()->getCancelReason() ?? '');
    }

    #[TestDox('Les mises posées sur un match annulé sont rendues, entières')]
    public function testTheStakesPlacedOnACancelledMatchAreGivenBackInFull(): void
    {
        $this->bets('Sonia', 'Équipe Alice', 10);

        $this->reachesAndLeavesTheTeamMatchesPhase();

        self::assertSame(MarketStatus::Voided, $this->market()->getStatus());
        self::assertSame(10, $this->refundOf('Sonia'));
    }

    #[TestDox('Le desk annonce ce que la clôture emporterait, matchs compris')]
    public function testTheDeskAnnouncesWhatTheClosingWouldTakeAwayMatchesIncluded(): void
    {
        $this->reachesTheTeamMatchesPhase();

        $phase = $this->event->getActivePhase();
        self::assertNotNull($phase);

        $pending = self::getContainer()->get(\App\Module\Teams\Contract\PendingTeamMatchesReaderInterface::class)
            ->pendingTeamMatchIds($phase->getId());
        self::assertCount(1, $pending);

        // Le compte que l'écran Direction affiche : « 0 marché remboursé »
        // devant un marché ouvert serait un mensonge.
        self::assertSame(
            1,
            self::getContainer()->get(\App\Module\Betting\Contract\MarketLocatorInterface::class)
                ->countRefundableMarketsOfTeamMatches($this->event, $pending),
        );
    }

    #[TestDox('Un match déjà réglé n\'est pas emporté par la clôture')]
    public function testAnAlreadySettledMatchIsNotTakenAwayByTheClosing(): void
    {
        $match = $this->matchOfTheDay();
        $record = self::getContainer()->get(\App\Module\Teams\Service\RecordTeamMatchLeg::class);
        $record($match, $this->teamOf('Équipe Alice'));
        $record($this->matchOfTheDay(), $this->teamOf('Équipe Alice'));
        $record($this->matchOfTheDay(), $this->teamOf('Équipe Alice'));

        $this->reachesAndLeavesTheTeamMatchesPhase();

        self::assertSame(TeamMatchStatus::Settled, $this->matchOfTheDay()->getStatus());
        self::assertSame(MarketStatus::Settled, $this->market()->getStatus());
    }

    private function bets(string $nickname, string $camp, int $amount): void
    {
        self::getContainer()->get(PlaceBet::class)(
            $this->player($nickname),
            $this->campOf($camp),
            $amount,
        );
    }

    private function campOf(string $label): Outcome
    {
        foreach ($this->market()->getOutcomes() as $outcome) {
            if ($outcome->getLabel() === $label) {
                return $outcome;
            }
        }

        self::fail(\sprintf('Le camp « %s » n\'est pas de ce marché.', $label));
    }

    private function refundOf(string $nickname): int
    {
        $given = 0;

        /** @var list<LedgerEntry> $entries */
        $entries = self::getContainer()->get(LedgerEntryRepository::class)
            ->findBy(['kind' => LedgerKind::BetRefund]);

        foreach ($entries as $entry) {
            if ($entry->getParticipant()?->getNickname() === $nickname) {
                $given += $entry->getAmount();
            }
        }

        return $given;
    }

    /**
     * Le programme jusqu'au dimanche matin. C'est l'activation de la phase qui
     * pose le round robin — le chemin de production, et le seul.
     */
    private function reachesTheTeamMatchesPhase(): void
    {
        $phases = self::getContainer()->get(ChangePhase::class);

        if (EventStatus::Running !== $this->event->getStatus()) {
            $phases->start($this->event);
        }

        while (PhaseKind::TeamMatches !== $this->event->getActivePhase()?->getKind()) {
            $phases->next($this->event);
        }

        // Le dimanche ne pose plus rien à l'activation : les matchs naissent à
        // la publication d'un tour d'équipes (#148). L'aide est rappelée par
        // les tests après la mise en place, et un seul tour suffit.
        if ([] === self::getContainer()->get(TeamMatchRepository::class)->ofEvent($this->event)) {
            self::publishTeamRounds($this->event, withBets: true);
        }
    }

    private function reachesAndLeavesTheTeamMatchesPhase(): void
    {
        $this->reachesTheTeamMatchesPhase();
        self::getContainer()->get(ChangePhase::class)->next($this->event);
    }

    private function matchOfTheDay(): TeamMatch
    {
        $matches = self::getContainer()->get(TeamMatchRepository::class)->ofEvent($this->event);
        self::assertCount(1, $matches);

        return $matches[0];
    }

    private function market(): Market
    {
        $market = self::getContainer()->get(MarketRepository::class)
            ->findOneBySubject(SubjectType::TeamMatch, $this->matchOfTheDay()->getId(), MarketKind::Winner);
        self::assertInstanceOf(Market::class, $market);

        return $market;
    }

    private function teamOf(string $name): Team
    {
        foreach (self::getContainer()->get(TeamRepository::class)->ofEvent($this->event) as $team) {
            if ($team->getName() === $name) {
                return $team;
            }
        }

        self::fail(\sprintf('L\'équipe « %s » n\'existe pas.', $name));
    }

    /**
     * @param list<string> ...$rosters
     */
    private function composes(array ...$rosters): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $seed = 1;

        foreach ($rosters as $roster) {
            $team = null;

            foreach ($roster as $nickname) {
                $player = $this->player($nickname);
                $team ??= new Team($this->event, $player, $seed);
                $entityManager->persist($team);
                $entityManager->persist(new TeamMember($team, $player));
            }

            ++$seed;
        }

        $entityManager->flush();
    }

    private function player(string $nickname): Participant
    {
        if (isset($this->players[$nickname])) {
            return $this->players[$nickname];
        }

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $participant = new Participant($this->event, Nickname::fromString($nickname), 'renard', ParticipantRole::Player);
        $entityManager->persist($participant);
        $entityManager->flush();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(
            new ParticipantJoined($participant->getId(), $this->event->getId(), ParticipantRole::Player),
        );

        return $this->players[$nickname] = $participant;
    }
}
