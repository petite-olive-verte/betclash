<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Betting\Service\Wallet;
use App\Module\Core\Domain\MasterView;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Core\Service\ProjectScreen;
use App\Module\Games\Contract\ScoringMode;
use App\Module\Games\Domain\GameFormat;
use App\Module\Games\Entity\Game;
use App\Module\Games\Repository\GameRepository;
use App\Module\Teams\Domain\Exception\InvalidTeamMatch;
use App\Module\Teams\Domain\RoundRobin;
use App\Module\Teams\Domain\TeamMatchStatus;
use App\Module\Teams\Domain\TeamRankingRow;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamBattle;
use App\Module\Teams\Entity\TeamMember;
use App\Module\Teams\Entity\TeamRound;
use App\Module\Teams\Repository\TeamBattleRepository;
use App\Module\Teams\Repository\TeamMatchRepository;
use App\Module\Teams\Repository\TeamRepository;
use App\Module\Teams\Service\DesignateSurvivor;
use App\Module\Teams\Service\GenerateTeamRound;
use App\Module\Teams\Service\PublishTeamRound;
use App\Module\Teams\Service\TeamStandings;
use App\Tests\Support\Avatars;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * La bataille au dernier survivant (#278) : toutes les équipes dans une seule
 * partie, et le desk qui désigne le dernier debout.
 *
 * Les jeux d'équipe sont réglés « Dernier survivant » avant la publication,
 * comme l'organisateur le fait pour la bataille des ballons (#276).
 */
final class DeskTeamBattleTest extends WebTestCase
{
    private const string PASSWORD = 'change-moi';

    private const string MASTER_TOKEN = 'jeton-de-l-ecran-maitre';

    private KernelBrowser $client;

    private string $code;

    protected function setUp(): void
    {
        $this->client = self::createClient();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        foreach (LedgerGuard::install() as $sql) {
            $entityManager->getConnection()->executeStatement($sql);
        }

        $this->code = self::getContainer()->get(OlympiadeFixtures::class)->load()->getJoinCode()->value;

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();

        foreach (['Alice', 'Malo', 'Zoé', 'Lina', 'Bob', 'Nour'] as $nickname) {
            $this->joins($nickname);
        }

        $this->joins('Olive');
        $this->takesTheDesk();

        $this->composes(['Alice', 'Malo'], ['Zoé', 'Lina'], ['Bob', 'Nour']);
        $this->playsTeamGamesToTheLastStanding();
        $this->reachesTheTeamMatchesPhase();
        $this->publishes($this->teamGames()[1]);
    }

    #[TestDox('Un tour sur un jeu au dernier survivant donne une seule bataille, toutes les équipes ensemble, sans match')]
    public function testARoundOnALastStandingGameGivesOneBattle(): void
    {
        self::assertCount(1, self::getContainer()->get(TeamBattleRepository::class)->ofEvent($this->event()));
        self::assertSame([], self::getContainer()->get(TeamMatchRepository::class)->ofEvent($this->event()));
        self::assertSame(TeamMatchStatus::Announced, $this->battle()->getStatus());
    }

    #[TestDox('La liste du desk montre la bataille, et sa feuille les joueurs de chaque équipe')]
    public function testTheDeskListsTheBattleAndItsPlayers(): void
    {
        $crawler = $this->client->request('GET', '/e/'.$this->code.'/desk/matches');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.row__nickname', 'Toutes les équipes');

        $crawler = $this->client->click($crawler->filter('a.row--tap')->link());

        self::assertResponseIsSuccessful();
        self::assertCount(6, $crawler->filter('input[name="survivor"]'));
        self::assertSame(['Équipe Alice', 'Équipe Zoé', 'Équipe Bob'], $crawler->filter('legend')->each(static fn ($legend): string => \trim($legend->text())));
    }

    #[TestDox('Désigner le survivant passe par l\'écran du verdict, puis donne la victoire à son équipe, prime comprise')]
    public function testDesignatingTheSurvivorGivesTheWinToHisTeam(): void
    {
        $before = $this->balanceOf('Lina');

        $crawler = $this->client->request('GET', $this->sheet().'/survivor', ['survivor' => $this->participant('Zoé')->getId()->toRfc4122()]);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.verdict__who', 'Zoé, dernier debout');
        self::assertSame(TeamMatchStatus::Announced, $this->battle()->getStatus());

        $this->client->submit($crawler->filter('form[method="post"]')->form());

        self::assertResponseRedirects($this->sheet());
        $battle = $this->battle();
        self::assertSame(TeamMatchStatus::Settled, $battle->getStatus());
        self::assertSame('Zoé', $battle->getSurvivor()?->getNickname());
        self::assertSame('Équipe Zoé', $battle->getWinner()?->getName());
        self::assertSame($before + $this->event()->getRules()->betting->rewards->teamMatchWon, $this->balanceOf('Lina'));

        $rows = self::getContainer()->get(TeamStandings::class)->rows($this->event());
        self::assertSame(
            [$this->team('Équipe Zoé')->getId()->toRfc4122(), $this->event()->getRules()->teams->pointsForAWin(), 1, 0],
            [$rows[0]->teamId, $rows[0]->points, $rows[0]->wins, $rows[0]->legsDiff()],
        );
        self::assertSame([0, 0], \array_map(static fn (TeamRankingRow $row): int => $row->losses, \array_slice($rows, 1)));
    }

    #[TestDox('La prime va à chaque joueur de l\'équipe du survivant, survivant compris, et à personne d\'autre ; aucun marché ne s\'ouvre')]
    public function testThePrimeGoesToTheWholeWinningTeamOnly(): void
    {
        $before = \array_map($this->balanceOf(...), ['Zoé', 'Lina', 'Alice', 'Bob']);
        $prime = $this->event()->getRules()->betting->rewards->teamMatchWon;

        $this->client->submit($this->confirm('Zoé')->filter('form[method="post"]')->form());

        self::assertSame(
            [$before[0] + $prime, $before[1] + $prime, $before[2], $before[3]],
            \array_map($this->balanceOf(...), ['Zoé', 'Lina', 'Alice', 'Bob']),
        );
        self::assertSame(0, self::getContainer()->get(MarketRepository::class)->count(['event' => $this->event()]));
    }

    #[TestDox('Deux téléphones confirment : le second voit l\'écran de conflit, et rien ne s\'écrit deux fois')]
    public function testASecondConfirmationMeetsTheConflictScreen(): void
    {
        $first = $this->confirm('Zoé')->filter('form[method="post"]')->form();
        $second = $this->confirm('Bob')->filter('form[method="post"]')->form();

        $this->client->submit($first);
        $this->client->submit($second);

        self::assertResponseStatusCodeSame(409);
        self::assertSelectorTextContains('.card__text', 'Un autre téléphone a désigné Zoé');
        self::assertSame('Zoé', $this->battle()->getSurvivor()?->getNickname());
    }

    #[TestDox('Un joueur changé d\'équipe entre l\'écran du verdict et la confirmation : refus, rien ne s\'écrit')]
    public function testAPlayerMovedBeforeTheConfirmationIsRefused(): void
    {
        $form = $this->confirm('Zoé')->filter('form[method="post"]')->form();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $member = $entityManager->getRepository(TeamMember::class)->findOneBy(['participant' => $this->participant('Zoé')]);
        self::assertInstanceOf(TeamMember::class, $member);
        $entityManager->remove($member);
        $entityManager->flush();
        $entityManager->persist(new TeamMember($this->team('Équipe Bob'), $this->participant('Zoé')));
        $entityManager->flush();

        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'Zoé a changé d\'équipe');
        self::assertSame(TeamMatchStatus::Announced, $this->battle()->getStatus());
    }

    #[TestDox('« Match suivant » rend le mur que le verdict de la bataille tenait')]
    public function testNextMatchReleasesTheWall(): void
    {
        $this->client->submit($this->confirm('Bob')->filter('form[method="post"]')->form());
        self::assertSame($this->battle()->getId()->toRfc4122(), $this->event()->getMasterFocusMatchId()?->toRfc4122());

        $crawler = $this->client->request('GET', $this->sheet());
        $this->client->submit($crawler->selectButton('Match suivant')->form());

        self::assertResponseRedirects('/e/'.$this->code.'/desk/matches');
        self::assertNull($this->event()->getMasterFocusMatchId());
    }

    #[TestDox('La page Direction compte la bataille en suspens dans ce que la clôture annulera')]
    public function testDirectionCountsThePendingBattle(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/desk/direction');

        self::assertSelectorTextContains('.card__hint', '1 rencontre non jouée sera annulée');
    }

    #[TestDox('Une bataille n\'avance pas la rotation : le tour à matchs suivant est le premier cran')]
    public function testABattleDoesNotAdvanceTheRotation(): void
    {
        $event = $this->event();
        $ids = \array_map(static fn (Team $team): string => $team->getId()->toRfc4122(), self::getContainer()->get(TeamRepository::class)->ofEvent($event));
        self::getContainer()->get(DesignateSurvivor::class)($this->battle(), $this->participant('Bob'));

        $preview = self::getContainer()->get(GenerateTeamRound::class)($this->event(), $this->teamGames()[0]->getId()->toRfc4122());

        self::assertSame(2, $preview->number);
        self::assertEquals(RoundRobin::round($ids, 0, [])->matches, $preview->pairing->matches);
    }

    #[TestDox('Une bataille publiée pendant qu\'un match reste à jouer ne prend pas le mur')]
    public function testABattlePublishedWhileAMatchIsPendingLeavesTheWall(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/master?t='.self::MASTER_TOKEN);
        $this->publishes($this->teamGames()[0]);
        self::getContainer()->get(ProjectScreen::class)->followMatch($this->event(), null);
        $this->publishes($this->teamGames()[2]);

        $this->client->request('GET', '/e/'.$this->code.'/master?t='.self::MASTER_TOKEN);

        self::assertNull($this->event()->getMasterFocusMatchId());
        self::assertCount(0, $this->client->getCrawler()->filter('.master-battle__teams'));
    }

    #[TestDox('Un joueur hors équipe ne peut pas être le survivant : refus lisible')]
    public function testAPlayerOutsideTheTeamsIsRefused(): void
    {
        $this->joins('Curieuse');
        $this->takesTheDesk();

        $this->client->request('GET', $this->sheet().'/survivor', ['survivor' => $this->participant('Curieuse')->getId()->toRfc4122()]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'Choisis le survivant parmi les joueurs des équipes.');

        $form = $this->confirm('Zoé')->filter('form[method="post"]')->form();
        $form['survivor'] = $this->participant('Curieuse')->getId()->toRfc4122();
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'Curieuse n\'est dans aucune équipe');

        $this->expectException(InvalidTeamMatch::class);
        $this->expectExceptionMessage('Curieuse n\'est dans aucune équipe');

        self::getContainer()->get(DesignateSurvivor::class)($this->battle(), $this->participant('Curieuse'));
    }

    #[TestDox('Le mur montre la bataille et ses équipes, puis le survivant et son équipe')]
    public function testTheWallShowsTheBattleThenTheSurvivor(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/master?t='.self::MASTER_TOKEN);

        self::assertSame(MasterView::TeamMatch, $this->event()->getMasterView());
        self::assertSelectorTextContains('.master-duel__legs', 'Toutes les équipes');
        self::assertCount(3, $this->client->getCrawler()->filter('.master-battle__teams li'));

        self::getContainer()->get(DesignateSurvivor::class)($this->battle(), $this->participant('Bob'));

        $this->client->request('GET', '/e/'.$this->code.'/master?t='.self::MASTER_TOKEN);

        self::assertSelectorTextContains('.master-duel__score', 'Bob');
        self::assertSelectorTextContains('.master-duel__game', 'Équipe Bob gagne la bataille');
    }

    #[TestDox('La phase qui se ferme annule une bataille sans survivant')]
    public function testClosingThePhaseCancelsAPendingBattle(): void
    {
        self::getContainer()->get(ChangePhase::class)->next($this->event());

        self::assertSame(TeamMatchStatus::Cancelled, $this->battle()->getStatus());
    }

    /**
     * L'organisateur règle les jeux d'équipe (#276) : le premier en manches,
     * les autres « Dernier survivant », sans paris.
     */
    private function playsTeamGamesToTheLastStanding(): void
    {
        foreach (\array_slice($this->teamGames(), 1) as $game) {
            $game->configure(ScoringMode::LastStanding, false);
        }

        self::getContainer()->get(EntityManagerInterface::class)->flush();
    }

    /** @return list<Game> */
    private function teamGames(): array
    {
        $games = \array_values(\array_filter(
            self::getContainer()->get(GameRepository::class)->catalogue($this->event()),
            static fn (Game $game): bool => GameFormat::Team === $game->getFormat(),
        ));
        self::assertGreaterThanOrEqual(3, \count($games));

        return $games;
    }

    private function publishes(Game $game): TeamRound
    {
        $event = $this->event();

        return self::getContainer()->get(PublishTeamRound::class)(
            $event,
            self::getContainer()->get(GenerateTeamRound::class)($event, $game->getId()->toRfc4122()),
        );
    }

    private function confirm(string $survivor): Crawler
    {
        return $this->client->request('GET', $this->sheet().'/survivor', ['survivor' => $this->participant($survivor)->getId()->toRfc4122()]);
    }

    private function battle(): TeamBattle
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $battles = self::getContainer()->get(TeamBattleRepository::class)->ofEvent($this->event());
        self::assertCount(1, $battles);

        return $battles[0];
    }

    private function sheet(): string
    {
        return '/e/'.$this->code.'/desk/battles/'.$this->battle()->getId()->toRfc4122();
    }

    private function balanceOf(string $nickname): int
    {
        return self::getContainer()->get(Wallet::class)->balance($this->participant($nickname));
    }

    private function team(string $name): Team
    {
        foreach (self::getContainer()->get(TeamRepository::class)->ofEvent($this->event()) as $team) {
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
                $player = $this->participant($nickname);
                $team ??= new Team($this->event(), $player, $seed);
                $entityManager->persist($team);
                $entityManager->persist(new TeamMember($team, $player));
            }

            ++$seed;
        }

        $entityManager->flush();
    }

    private function reachesTheTeamMatchesPhase(): void
    {
        $event = $this->event();
        $phases = self::getContainer()->get(ChangePhase::class);
        $phases->start($event);

        while (PhaseKind::TeamMatches !== $event->getActivePhase()?->getKind()) {
            $phases->next($event);
        }
    }

    private function event(): Event
    {
        $event = self::getContainer()->get(EventRepository::class)->findOneBy(['joinCode' => $this->code]);
        self::assertInstanceOf(Event::class, $event);

        return $event;
    }

    private function participant(string $nickname): Participant
    {
        $participant = self::getContainer()->get(ParticipantRepository::class)
            ->findOneBy(['event' => $this->event(), 'nickname' => $nickname]);
        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }

    private function takesTheDesk(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/staff');
        $this->client->submitForm('Entrer comme commissaire', ['password' => self::PASSWORD]);
        $this->client->followRedirect();
    }

    private function joins(string $nickname): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'nickname' => $nickname,
            'avatar' => Avatars::next(),
            'role' => 'player',
        ]);
        $this->client->followRedirect();
    }
}
