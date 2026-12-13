<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\ChristmasFixtures;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Betting\Service\PlaceBet;
use App\Module\Core\Domain\EventMode;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\MasterView;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Games\Contract\ScoringMode;
use App\Module\Games\Entity\Game;
use App\Module\Teams\Domain\TeamMatchStatus;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamBattle;
use App\Module\Teams\Entity\TeamMember;
use App\Module\Teams\Repository\TeamBattleRepository;
use App\Module\Teams\Repository\TeamMatchRepository;
use App\Module\Teams\Repository\TeamMemberRepository;
use App\Module\Teams\Repository\TeamRepository;
use App\Module\Teams\Service\CastSloganVote;
use App\Module\Teams\Service\DesignateSurvivor;
use App\Module\Teams\Service\GenerateTeamRound;
use App\Module\Teams\Service\OpenTeamMatchBets;
use App\Module\Teams\Service\PublishTeamRound;
use App\Module\Teams\Service\RecordTeamMatchPoints;
use App\Module\Teams\Service\WriteSlogan;
use App\Module\Titles\Contract\CeremonyReaderInterface;
use App\Module\Titles\Contract\DecoratedTitle;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * L'Olympiade de Noël montée par `betclash:playtest --noel` (#282), pour la
 * répéter avant le jour J : sa forme, puis la soirée jouée d'un bout à
 * l'autre, des slogans à la cérémonie.
 */
final class ChristmasPlaytestTest extends KernelTestCase
{
    /** Les points que chaque équipe marque à chaque match. */
    private const array STRENGTH = ['Les Lutins' => 40, 'Les Étoiles' => 30, 'Les Rennes' => 20, 'Les Sapins' => 10];

    private KernelInterface $testKernel;

    protected function setUp(): void
    {
        $this->testKernel = self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        foreach (LedgerGuard::install() as $sql) {
            $entityManager->getConnection()->executeStatement($sql);
        }
    }

    #[TestDox('La soirée a ses quatre phases, ses trois jeux et ses titres dans l\'ordre de la cérémonie')]
    public function testTheEveningHasItsPhasesGamesAndTitles(): void
    {
        $this->runCommand()->assertCommandIsSuccessful();
        $event = $this->evening();

        self::assertSame(EventStatus::Open, $event->getStatus());
        self::assertSame(EventMode::ChristmasLyve, $event->getMode());
        self::assertSame(
            [[1, PhaseKind::Slogans], [2, PhaseKind::TeamMatches], [3, PhaseKind::SloganVote], [4, PhaseKind::Ceremony]],
            \array_map(static fn (Phase $phase): array => [$phase->getPosition(), $phase->getKind()], $this->phases($event)),
        );
        self::assertSame(
            [['Pong-œuf', ScoringMode::Points, true], ['Car-ton palet', ScoringMode::Points, true], ['Bataille des ballons', ScoringMode::LastStanding, false]],
            \array_map(static fn (Game $game): array => [$game->getName(), $game->getScoring(), $game->opensBets()], $this->games($event)),
        );
        self::assertSame(['best_slogan', 'best_bettor', 'team_champion', 'winner_of_winners'], $event->getRules()->titles);
    }

    #[TestDox('Vingt joueurs sont placés en quatre équipes nommées de cinq ; l\'Arbitre est spectateur, sans équipe')]
    public function testTwentyPlayersSitInFourNamedTeams(): void
    {
        $this->runCommand();
        $event = $this->evening();

        self::assertSame(ChristmasFixtures::TEAMS, $this->rosters($event));
        self::assertCount(20, self::getContainer()->get(ParticipantRepository::class)->players($event));

        $referee = $this->participant($event, 'Arbitre');
        self::assertSame(ParticipantRole::Spectator, $referee->getRole());
        self::assertNull(self::getContainer()->get(TeamMemberRepository::class)->of($event, $referee));
    }

    #[TestDox('Le résumé donne le code de reprise de chaque joueur, et ce code reprend bien sa place')]
    public function testTheSummaryGivesEachPlayersRecoveryCode(): void
    {
        $display = $this->runCommand()->getDisplay();
        $event = $this->evening();

        foreach (['Alice', 'Bob', 'Zoé', 'Théo'] as $nickname) {
            self::assertSame(1, \preg_match('/'.\preg_quote($nickname, '/').'\s+(\d{4})/u', $display, $found), $nickname);
            self::assertTrue($this->participant($event, $nickname)->hasRecoveryCode($found[1]), $nickname);
        }

        self::assertStringContainsString('/e/'.$event->getJoinCode()->value.'/master', $display);
        self::assertStringContainsString('BETCLASH_STAFF_PASSWORD', $display);
        $password = $_ENV['BETCLASH_STAFF_PASSWORD'] ?? '';
        self::assertIsString($password);
        self::assertNotSame('', $password);
        self::assertStringNotContainsString($password, $display);
    }

    #[TestDox('Le mur s\'ouvre sur le lobby et son QR, pas sur les équipes')]
    public function testTheWallOpensOnTheLobby(): void
    {
        $this->runCommand();

        self::assertSame(MasterView::Lobby, $this->evening()->getMasterView());
    }

    #[TestDox('Huit joueurs : quatre équipes de deux, les deux premiers de chaque équipe')]
    public function testEightPlayersMakeFourTeamsOfTwo(): void
    {
        $this->runCommand(['--joueurs' => '8'])->assertCommandIsSuccessful();

        self::assertSame(
            ['Les Lutins' => ['Alice', 'Malo'], 'Les Rennes' => ['Bob', 'Lou'], 'Les Étoiles' => ['Zoé', 'Lina'], 'Les Sapins' => ['Paul', 'Rose']],
            $this->rosters($this->evening()),
        );
        self::assertCount(8, self::getContainer()->get(ParticipantRepository::class)->players($this->evening()));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unevenHeadcounts(): iterable
    {
        yield 'pas un multiple de 4' => ['10'];
        yield 'moins de 4' => ['0'];
        yield 'plus de 20' => ['24'];
        yield 'pas un nombre' => ['huit'];
    }

    #[DataProvider('unevenHeadcounts')]
    #[TestDox('Un effectif qui ne se partage pas en quatre équipes égales est refusé, sans rien créer')]
    public function testAnUnevenHeadcountIsRefused(string $headcount): void
    {
        $tester = $this->runCommand(['--joueurs' => $headcount]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        // Le bloc d'erreur replie ses lignes : on relit le texte d'un seul tenant.
        self::assertStringContainsString('multiple de 4', (string) \preg_replace('/[\s\[\]]+/u', ' ', \str_replace('[ERROR]', '', $tester->getDisplay())));
        self::assertSame([], self::getContainer()->get(EventRepository::class)->findAll());
    }

    #[TestDox('--joueurs sans --noel est refusé, sans rien créer')]
    public function testThePlayersOptionNeedsTheChristmasOption(): void
    {
        $tester = new CommandTester((new Application($this->testKernel))->find('betclash:playtest'));
        $tester->execute(['--joueurs' => '8']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('--noel', $tester->getDisplay());
        self::assertSame([], self::getContainer()->get(EventRepository::class)->findAll());
    }

    #[TestDox('En sortie machine, chaque joueur a sa ligne : son équipe, son pseudo et son lien de reprise signé')]
    public function testTheShellOutputGivesEachPlayersLink(): void
    {
        $display = $this->runCommand(['--joueurs' => '8', '--format' => 'shell'])->getDisplay();
        $event = $this->evening();

        \preg_match_all('/^PLAYER=(.+)$/m', $display, $lines);
        self::assertCount(8, $lines[1]);
        [$team, $nickname, $link] = \explode('|', $lines[1][0]);

        self::assertSame(['Les Lutins', 'Alice'], [$team, $nickname]);
        self::assertStringContainsString('/e/'.$event->getJoinCode()->value.'/recovery', $link);
        self::assertStringContainsString('participant='.$this->participant($event, 'Alice')->getId()->toRfc4122(), $link);
        self::assertStringContainsString('_hash=', $link);
        // Trois champs, jamais le code de reprise : la sortie machine peut finir
        // dans un fichier, le code ne s'écrit nulle part (ADR-044).
        foreach ($lines[1] as $line) {
            self::assertCount(3, \explode('|', $line));
        }

        self::assertStringNotContainsString('Code de reprise', $display);
    }

    #[TestDox('Le résumé donne aussi le lien de connexion de chaque joueur')]
    public function testTheSummaryGivesEachPlayersLink(): void
    {
        $display = $this->runCommand(['--joueurs' => '8'])->getDisplay();
        $event = $this->evening();

        foreach (['Alice', 'Lou', 'Lina', 'Rose'] as $nickname) {
            self::assertStringContainsString($nickname.' · http', $display);
            self::assertStringContainsString('participant='.$this->participant($event, $nickname)->getId()->toRfc4122(), $display);
        }
    }

    #[TestDox('Deux lancements donnent deux soirées distinctes, chacune avec ses seules quatre équipes')]
    public function testTwoRunsGiveTwoEveningsWithoutDuplicates(): void
    {
        $this->runCommand();
        $this->runCommand();

        $evenings = self::getContainer()->get(EventRepository::class)->findAll();

        self::assertCount(2, $evenings);
        self::assertNotSame($evenings[0]->getJoinCode()->value, $evenings[1]->getJoinCode()->value);

        foreach ($evenings as $event) {
            self::assertCount(4, self::getContainer()->get(TeamRepository::class)->ofEvent($event));
            self::assertCount(20, self::getContainer()->get(ParticipantRepository::class)->players($event));
        }
    }

    #[TestDox('L\'Olympiade de Noël se joue de bout en bout : slogans, deux jeux aux points avec un pari, bataille, vote, puis les quatre titres')]
    public function testTheEveningPlaysFromSlogansToCeremony(): void
    {
        $this->runCommand();
        $event = $this->evening();
        $phases = self::getContainer()->get(ChangePhase::class);

        $phases->start($event);
        $slogans = ['Les Lutins' => 'Petits mais costauds', 'Les Rennes' => 'On tire tout', 'Les Étoiles' => 'On brille ensemble', 'Les Sapins' => 'Toujours verts'];

        foreach (ChristmasFixtures::TEAMS as $team => $nicknames) {
            self::getContainer()->get(WriteSlogan::class)->byMember($this->evening(), $this->participant($event, $nicknames[0]), $slogans[$team]);
        }

        $phases->next($this->evening());

        // Les Lutins gagnent chacun de leurs matchs : avec la bataille, ils
        // sont seuls à trois victoires, et l'équipe championne ne se discute pas.
        $this->playsRound('Pong-œuf');
        $bettor = $this->betsOnTheLutinsOrTheStronger();
        $this->scoresTheRound();
        $this->playsRound('Car-ton palet');
        $this->scoresTheRound();

        $this->playsRound('Bataille des ballons');
        $battles = \array_values(\array_filter(self::getContainer()->get(TeamBattleRepository::class)->ofEvent($this->evening()), static fn (TeamBattle $battle): bool => $battle->isPending()));
        self::assertCount(1, $battles);
        self::getContainer()->get(DesignateSurvivor::class)($battles[0], $this->participant($event, 'Alice'));

        $phases->next($this->evening());
        $cast = self::getContainer()->get(CastSloganVote::class);

        foreach (['Alice' => ['Les Étoiles', 'Les Rennes', 'Les Sapins'], 'Bob' => ['Les Étoiles', 'Les Lutins', 'Les Sapins'], 'Paul' => ['Les Lutins', 'Les Étoiles', 'Les Rennes']] as $voter => $ranking) {
            $cast($this->evening(), $this->participant($event, $voter), \array_map(fn (string $name): string => $this->team($name)->getId()->toRfc4122(), $ranking));
        }

        $phases->next($this->evening());
        self::assertSame(PhaseKind::Ceremony, $this->evening()->getActivePhase()?->getKind());

        $titles = self::getContainer()->get(CeremonyReaderInterface::class)->titles($this->evening());

        self::assertSame(['best_slogan', 'best_bettor', 'team_champion', 'winner_of_winners'], \array_map(static fn (DecoratedTitle $title): string => $title->key, $titles));
        self::assertSame('Les Étoiles', $titles[0]->winner()?->name);
        self::assertSame('On brille ensemble', $titles[0]->winner()->slogan);
        self::assertSame($bettor, $titles[1]->winner()?->name);
        self::assertSame('Les Lutins', $titles[2]->winner()?->name);
        self::assertSame('Alice', $titles[3]->winner()?->name);
        self::assertSame('Les Lutins', $titles[3]->winner()->teamName);
    }

    /**
     * @param array<string, string> $options
     */
    private function runCommand(array $options = []): CommandTester
    {
        $tester = new CommandTester((new Application($this->testKernel))->find('betclash:playtest'));
        $tester->execute(['--noel' => true, ...$options]);

        return $tester;
    }

    /** La soirée montée : le seul évènement en base. */
    private function evening(): Event
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $events = self::getContainer()->get(EventRepository::class)->findAll();
        self::assertCount(1, $events);

        return $events[0];
    }

    /** Le desk publie le tour d'un jeu, comme depuis son écran. */
    private function playsRound(string $game): void
    {
        $event = $this->evening();
        $id = null;

        foreach ($this->games($event) as $candidate) {
            if ($game === $candidate->getName()) {
                $id = $candidate->getId()->toRfc4122();
            }
        }

        self::assertNotNull($id, $game);
        self::getContainer()->get(PublishTeamRound::class)($event, self::getContainer()->get(GenerateTeamRound::class)($event, $id));
    }

    /** Lu dans l'unité de travail en cours, sans la vider : il sert aussitôt. */
    /**
     * Le score de chaque match du tour en cours, à la force de ses équipes :
     * Lutins, puis Étoiles, Rennes et Sapins.
     */
    private function scoresTheRound(): void
    {
        foreach (self::getContainer()->get(TeamMatchRepository::class)->ofEvent($this->evening()) as $match) {
            if (TeamMatchStatus::Settled === $match->getStatus()) {
                continue;
            }

            self::getContainer()->get(RecordTeamMatchPoints::class)($match, self::STRENGTH[$match->getTeamA()->getName()], self::STRENGTH[$match->getTeamB()->getName()]);
        }
    }

    /**
     * Un joueur d'une équipe qui ne joue pas mise sur le favori du premier
     * match de Pong-œuf : il gagne, et il est le seul parieur.
     *
     * @return string le pseudo du parieur
     */
    private function betsOnTheLutinsOrTheStronger(): string
    {
        $matches = self::getContainer()->get(TeamMatchRepository::class)->ofEvent($this->evening());
        self::assertNotEmpty($matches);
        $match = $matches[0];
        [$a, $b] = [$match->getTeamA()->getName(), $match->getTeamB()->getName()];
        $favourite = self::STRENGTH[$a] > self::STRENGTH[$b] ? $a : $b;
        $bystanders = \array_values(\array_diff(\array_keys(ChristmasFixtures::TEAMS), [$a, $b]));
        $bettor = ChristmasFixtures::TEAMS[$bystanders[0]][1];
        $participant = $this->participant($match->getEvent(), $bettor);

        // Le moment des paris de ce match (#294) : son marché ouvre ici.
        self::getContainer()->get(OpenTeamMatchBets::class)($match);
        $market = self::getContainer()->get(MarketRepository::class)->findOneBySubject(SubjectType::TeamMatch, $match->getId(), MarketKind::Winner);
        self::assertInstanceOf(Market::class, $market);

        foreach ($market->getOutcomes() as $outcome) {
            if ($favourite === $outcome->getLabel()) {
                self::getContainer()->get(PlaceBet::class)($participant, $outcome, 10);

                return $bettor;
            }
        }

        self::fail(\sprintf('Le camp « %s » n\'est pas de ce marché.', $favourite));
    }

    private function participant(Event $event, string $nickname): Participant
    {
        $event = self::getContainer()->get(EventRepository::class)->find($event->getId());
        self::assertInstanceOf(Event::class, $event);

        foreach (self::getContainer()->get(ParticipantRepository::class)->roster($event) as $participant) {
            if ($nickname === $participant->getNickname()) {
                return $participant;
            }
        }

        self::fail(\sprintf('Personne ne s\'appelle %s.', $nickname));
    }

    private function team(string $name): Team
    {
        // Sans vider l'unité de travail : le votant, lu juste avant, y reste.
        $events = self::getContainer()->get(EventRepository::class)->findAll();
        self::assertCount(1, $events);

        foreach (self::getContainer()->get(TeamRepository::class)->ofEvent($events[0]) as $team) {
            if ($name === $team->getName()) {
                return $team;
            }
        }

        self::fail(\sprintf('Aucune équipe ne s\'appelle %s.', $name));
    }

    /** @return array<string, list<string>> les pseudos de chaque équipe */
    private function rosters(Event $event): array
    {
        $members = self::getContainer()->get(TeamMemberRepository::class)->byTeam($event);
        $rosters = [];

        foreach (self::getContainer()->get(TeamRepository::class)->ofEvent($event) as $team) {
            $rosters[$team->getName()] = \array_map(static fn (TeamMember $member): string => $member->getParticipant()->getNickname(), $members[$team->getId()->toRfc4122()] ?? []);
        }

        return $rosters;
    }

    /** @return list<Phase> */
    private function phases(Event $event): array
    {
        $phases = $event->getPhases()->toArray();
        \usort($phases, static fn (Phase $a, Phase $b): int => $a->getPosition() <=> $b->getPosition());

        return $phases;
    }

    /** @return list<Game> */
    private function games(Event $event): array
    {
        /** @var list<Game> $games */
        $games = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Game::class)->findBy(['event' => $event], ['id' => 'ASC']);

        return $games;
    }
}
