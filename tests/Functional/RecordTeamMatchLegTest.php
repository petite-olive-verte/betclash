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
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\LedgerEntryRepository;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Event\ParticipantJoined;
use App\Module\Core\Service\ChangePhase;
use App\Module\Teams\Contract\TeamReaderInterface;
use App\Module\Teams\Domain\TeamMatchStatus;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Entity\TeamMember;
use App\Module\Teams\Event\TeamMatchSettled;
use App\Module\Teams\Event\TeamMatchStarted;
use App\Module\Teams\Service\RecordTeamMatchLeg;
use App\Module\Teams\Service\UndoLastTeamMatchLeg;
use App\Shared\Config\BetclashConfig;
use App\Shared\Realtime\Topic;
use App\Tests\Support\PublishesTeamRounds;
use App\Tests\Support\SpyBus;
use App\Tests\Support\SpyHub;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * La saisie d'un match d'équipe, du premier appui au verdict (MVP-21,
 * doc/03-flow-partie.md §6).
 *
 * C'est le même geste que celui du samedi — une manche pour l'une, une manche
 * pour l'autre — mais il paie beaucoup plus loin : la première manche ferme un
 * guichet, la dernière verse une prime à **chaque membre** de l'équipe
 * gagnante, règle le marché de toute la salle et réécrit le classement du
 * dimanche.
 */
final class RecordTeamMatchLegTest extends KernelTestCase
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

        // Deux équipes de deux : un tour d'équipes tient en un match, et la
        // prime se compte sur deux joueurs plutôt qu'un.
        $this->composes(['Alice', 'Malo'], ['Zoé', 'Lina']);
        $this->reachesTheTeamMatchesPhase();

        SpyBus::forget();
        SpyHub::forget();
    }

    #[TestDox('La première manche démarre le match et ferme le guichet')]
    public function testTheFirstLegStartsTheMatchAndClosesTheCounter(): void
    {
        $match = $this->match();

        $this->records($match, 'Équipe Alice');

        self::assertSame(TeamMatchStatus::Running, $this->match()->getStatus());
        self::assertCount(1, SpyBus::of(TeamMatchStarted::class));
        self::assertSame(MarketStatus::Closed, $this->market()->getStatus());
    }

    #[TestDox('Le score se relit des manches, dans l\'ordre de saisie')]
    public function testTheScoreIsReadBackFromTheLegs(): void
    {
        $match = $this->match();

        $this->records($match, 'Équipe Alice');
        $this->records($this->match(), 'Équipe Zoé');

        self::assertSame(1, $this->match()->getScoreA());
        self::assertSame(1, $this->match()->getScoreB());
    }

    #[TestDox('La manche décisive règle le match et désigne l\'équipe gagnante')]
    public function testTheDecidingLegSettlesTheMatchAndNamesTheWinningTeam(): void
    {
        $this->plays('Équipe Alice', 'Équipe Alice', 'Équipe Alice');

        $match = $this->match();
        self::assertSame(TeamMatchStatus::Settled, $match->getStatus());
        self::assertSame('Équipe Alice', $match->getWinner()?->getName());
        self::assertCount(1, SpyBus::of(TeamMatchSettled::class));
    }

    #[TestDox('Chaque membre de l\'équipe gagnante touche sa prime, capitaine compris')]
    public function testEveryMemberOfTheWinningTeamGetsTheirReward(): void
    {
        $this->plays('Équipe Alice', 'Équipe Alice', 'Équipe Alice');

        $reward = self::getContainer()->get(BetclashConfig::class)->defaultRules->betting->rewards->teamMatchWon;

        // Le capitaine est membre de sa propre équipe : il est du nombre.
        self::assertSame($reward, $this->rewardOf('Alice'));
        self::assertSame($reward, $this->rewardOf('Malo'));

        // Les perdantes ne touchent rien du terrain.
        self::assertSame(0, $this->rewardOf('Zoé'));
        self::assertSame(0, $this->rewardOf('Lina'));
    }

    #[TestDox('Le verdict rejoué ne paie pas deux fois')]
    public function testAReplayedVerdictDoesNotPayTwice(): void
    {
        $this->plays('Équipe Alice', 'Équipe Alice', 'Équipe Alice');

        $verdict = SpyBus::of(TeamMatchSettled::class)[0];
        self::getContainer()->get(MessageBusInterface::class)->dispatch($verdict);

        $reward = self::getContainer()->get(BetclashConfig::class)->defaultRules->betting->rewards->teamMatchWon;

        self::assertSame($reward, $this->rewardOf('Alice'));
        self::assertCount(2, $this->rewardEntries());
    }

    #[TestDox('Le marché se règle sur le camp de l\'équipe gagnante')]
    public function testTheMarketIsSettledOnTheWinningTeamCamp(): void
    {
        $this->plays('Équipe Zoé', 'Équipe Zoé', 'Équipe Zoé');

        $market = $this->market();

        self::assertSame(MarketStatus::Settled, $market->getStatus());
        self::assertSame('Équipe Zoé', $market->getWinningOutcome()?->getLabel());
    }

    #[TestDox('Le classement par équipe est réécrit au règlement')]
    public function testTheTeamRankingIsRewrittenOnSettlement(): void
    {
        $this->plays('Équipe Alice', 'Équipe Alice', 'Équipe Alice');

        $ranking = self::getContainer()->get(TeamReaderInterface::class)->ranking($this->event);

        self::assertCount(2, $ranking);
        self::assertSame('Équipe Alice', $ranking[0]->name);
        self::assertSame(1, $ranking[0]->rank);
        self::assertSame(4, $ranking[0]->points);
        self::assertSame(0, $ranking[1]->points);
    }

    #[TestDox('Le bilan de chaque équipe est écrit sur sa ligne, comme MVP-20 l\'avait promis')]
    public function testEachTeamBalanceIsWrittenOnItsOwnRow(): void
    {
        $this->plays('Équipe Alice', 'Équipe Alice', 'Équipe Alice');

        // `team_team.points/wins/losses` est la trace **durable** — celle
        // qu'on relit dans un `psql` le dimanche matin, et que MVP-20 avait
        // laissée à zéro en annonçant que MVP-21 la remplirait. Le classement
        // se recalcule et ne la lit pas : sans ce test, personne ne verrait
        // qu'elle a cessé d'être écrite.
        $winner = $this->team('Équipe Alice');
        self::assertSame(4, $winner->getPoints());
        self::assertSame(1, $winner->getWins());
        self::assertSame(0, $winner->getLosses());

        $loser = $this->team('Équipe Zoé');
        self::assertSame(0, $loser->getPoints());
        self::assertSame(0, $loser->getWins());
        self::assertSame(1, $loser->getLosses());
    }

    #[TestDox('Le mur se repeint sur la manche saisie, et trois fois sur celle qui règle le match')]
    public function testTheWallRepaintsOnTheRecordedLegAndThreeTimesOnTheDecidingOne(): void
    {
        // Le mur est déjà sur le match du moment, comme le suivi automatique
        // l'y met au coup d'envoi (#97) : sans ça, la première manche poserait
        // *aussi* la vue, et compterait pour deux. Le moment des paris l'avait
        // accroché à ce match-ci (#294) ; le coup d'envoi le rend à la file.
        $this->event->followMatch(null);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        SpyHub::forget();

        // Une manche ordinaire ne fait bouger que le score : une repeinte.
        $this->records($this->match(), 'Équipe Alice');
        self::assertCount(1, $this->wallUpdates(), 'La manche saisie n\'a pas repeint le mur.');

        // Le match se gagne en trois manches (#148) : la deuxième n'est pas
        // encore décisive.
        $this->records($this->match(), 'Équipe Alice');
        SpyHub::forget();

        // La manche décisive en fait bouger trois — le mur s'accroche au
        // verdict (#146), le classement par équipe se réécrit, et le score
        // part en dernier —, donc **trois** repeintes. Compter est ce qui
        // distingue les faits : sans celle du classement, le mur projetterait
        // le classement d'avant le verdict, et une simple assertion « quelque
        // chose est parti » ne le verrait pas.
        $this->records($this->match(), 'Équipe Alice');
        self::assertCount(3, $this->wallUpdates(), 'Le verdict n\'a pas repeint le mur trois fois.');
    }

    #[TestDox('Le greffier reprend la dernière manche tant que le match n\'est pas réglé')]
    public function testTheClerkTakesBackTheLastLegWhileTheMatchIsNotSettled(): void
    {
        $this->records($this->match(), 'Équipe Alice');

        self::getContainer()->get(UndoLastTeamMatchLeg::class)($this->match());

        $match = $this->match();
        self::assertSame(0, $match->getScoreA());
        self::assertSame(TeamMatchStatus::Running, $match->getStatus());
    }

    #[TestDox('Une manche de plus sur un match réglé est refusée')]
    public function testOneMoreLegOnASettledMatchIsRefused(): void
    {
        $this->plays('Équipe Alice', 'Équipe Alice', 'Équipe Alice');

        $this->expectException(\App\Module\Teams\Domain\Exception\InvalidTeamMatch::class);

        $this->records($this->match(), 'Équipe Alice');
    }

    /**
     * Le programme jusqu'au dimanche matin, puis le premier tour d'équipes
     * publié : c'est lui qui pose le match (#148).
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
        // la publication d'un tour d'équipes (#148).
        self::publishTeamRounds($this->event, withBets: true);
    }

    /** Jouer le match jusqu'au bout, manche par manche. */
    private function plays(string ...$winners): void
    {
        foreach ($winners as $winner) {
            $this->records($this->match(), $winner);
        }
    }

    /**
     * Ce que le vidéoprojecteur a reçu : la vue entière est repoussée sur
     * `state` à chaque fait qui la change (doc/07-temps-reel.md §3).
     *
     * @return list<object>
     */
    private function wallUpdates(): array
    {
        return SpyHub::on(Topic::state($this->event->getId()));
    }

    private function records(TeamMatch $match, string $teamName): void
    {
        self::getContainer()->get(RecordTeamMatchLeg::class)($match, $this->team($teamName));
    }

    /**
     * Les jetons de terrain touchés par un joueur — la prime du match, et rien
     * d'autre.
     */
    private function rewardOf(string $nickname): int
    {
        $paid = 0;

        foreach ($this->rewardEntries() as $entry) {
            if ($entry->getParticipant()?->getNickname() === $nickname) {
                $paid += $entry->getAmount();
            }
        }

        return $paid;
    }

    /** @return list<LedgerEntry> */
    private function rewardEntries(): array
    {
        /** @var list<LedgerEntry> $entries */
        $entries = self::getContainer()->get(LedgerEntryRepository::class)
            ->findBy(['kind' => LedgerKind::TeamMatchWon]);

        return $entries;
    }

    private function match(): TeamMatch
    {
        $matches = self::getContainer()->get(\App\Module\Teams\Repository\TeamMatchRepository::class)->ofEvent($this->event);
        self::assertCount(1, $matches);

        return $matches[0];
    }

    private function market(): Market
    {
        $market = self::getContainer()->get(MarketRepository::class)
            ->findOneBySubject(SubjectType::TeamMatch, $this->match()->getId(), MarketKind::Winner);
        self::assertInstanceOf(Market::class, $market);

        return $market;
    }

    private function team(string $name): Team
    {
        foreach (self::getContainer()->get(\App\Module\Teams\Repository\TeamRepository::class)->ofEvent($this->event) as $team) {
            if ($team->getName() === $name) {
                return $team;
            }
        }

        self::fail(\sprintf('L\'équipe « %s » n\'existe pas.', $name));
    }

    /**
     * Le commissaire pose les équipes : le premier pseudo de chaque liste en
     * est le capitaine, et il est membre de sa propre équipe (MVP-20).
     *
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

        // La cagnotte de départ, pour que les soldes soient ceux d'une vraie
        // partie : la prime s'ajoute à cent jetons, pas à rien.
        self::getContainer()->get(MessageBusInterface::class)->dispatch(
            new ParticipantJoined($participant->getId(), $this->event->getId(), ParticipantRole::Player),
        );

        return $this->players[$nickname] = $participant;
    }
}
