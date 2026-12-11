<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\MasterView;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Games\Contract\ScoringMode;
use App\Module\Games\Domain\GameFormat;
use App\Module\Games\Entity\Game;
use App\Module\Games\Repository\GameRepository;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Repository\TeamBattleRepository;
use App\Module\Teams\Repository\TeamRepository;
use App\Module\Teams\Service\CastSloganVote;
use App\Module\Teams\Service\ComposeTeams;
use App\Module\Teams\Service\DesignateSurvivor;
use App\Module\Teams\Service\GenerateTeamRound;
use App\Module\Teams\Service\PublishTeamRound;
use App\Module\Teams\Service\WriteSlogan;
use App\Module\Titles\Contract\CeremonyReaderInterface;
use App\Module\Titles\Contract\DecoratedTitle;
use App\Tests\Support\Avatars;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;

/**
 * La cérémonie de l'Olympiade de Noël (#281) : Meilleur slogan, Meilleur
 * parieur, Équipe championne, Gagnant des gagnants, dans l'ordre choisi.
 *
 * La soirée est jouée par les services, jusqu'à la cérémonie : quatre équipes
 * nommées, leurs slogans, une bataille des ballons, le vote du slogan. Le
 * desk révèle ensuite au mur, par ses formulaires.
 */
final class ChristmasCeremonyTest extends WebTestCase
{
    private const string MASTER_TOKEN = 'jeton-de-l-ecran-maitre';

    private const string DESK_PASSWORD = 'change-moi';

    private const array CHRISTMAS_TITLES = ['best_slogan', 'best_bettor', 'team_champion', 'winner_of_winners'];

    private const array ROSTERS = [
        'Les Rennes' => ['Alice', 'Malo'],
        'Les Lutins' => ['Zoé', 'Lina'],
        'Les Sapins' => ['Bob', 'Nour'],
        'Les Étoiles' => ['Inès', 'Tom'],
    ];

    private const array SLOGANS = [
        'Les Rennes' => 'Les rennes ne reculent jamais',
        'Les Lutins' => 'Petits mais costauds',
        'Les Sapins' => 'Toujours verts',
        'Les Étoiles' => 'On brille ensemble',
    ];

    private KernelBrowser $client;

    private string $code;

    /** @var array<string, array<Cookie>> */
    private array $phones = [];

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
        $this->christmasProgramme();

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();

        foreach ([...\array_merge(...\array_values(self::ROSTERS)), 'Olive'] as $nickname) {
            $this->joins($nickname);
        }

        $phases = self::getContainer()->get(ChangePhase::class);
        $phases->start($this->event());
        $compose = self::getContainer()->get(ComposeTeams::class);

        foreach (self::ROSTERS as $name => $players) {
            $team = $compose->createNamed($this->event(), $name);

            foreach ($players as $nickname) {
                $compose->assign($this->event(), $this->participant($nickname), $team);
            }

            self::getContainer()->get(WriteSlogan::class)->byMember($this->event(), $this->participant($players[0]), self::SLOGANS[$name]);
        }

        $phases->next($this->event());
    }

    #[TestDox('La cérémonie suit l\'ordre choisi : Meilleur slogan, Meilleur parieur, Équipe championne, Gagnant des gagnants')]
    public function testTheCeremonyFollowsTheChosenOrder(): void
    {
        $this->theBalloonBattleIsWonBy('Bob');
        $this->theSlogansAreVoted();
        $this->opensTheCeremony();

        self::assertSame(
            [['best_slogan', 'Meilleur slogan', 1], ['best_bettor', 'Meilleur parieur', 2], ['team_champion', 'Équipe championne', 3], ['winner_of_winners', 'Gagnant des gagnants', 4]],
            \array_map(static fn (DecoratedTitle $title): array => [$title->key, $title->label, $title->position], $this->titles()),
        );
    }

    #[TestDox('Le meilleur slogan va à l\'équipe en tête du vote ; le mur révèle ses marches 3e, 2e, puis 1re, et le slogan en grand')]
    public function testTheBestSloganIsRevealedThirdSecondFirst(): void
    {
        $this->theBalloonBattleIsWonBy('Bob');
        $this->theSlogansAreVoted();
        $this->opensTheCeremony();

        $title = $this->titles()[0];
        self::assertSame('Les Lutins', $title->winner()?->name);
        self::assertSame('Petits mais costauds', $title->winner()->slogan);
        self::assertSame($this->team('Les Lutins')->getId()->toRfc4122(), $title->winner()->teamId);

        $crawler = $this->revealsAndLooks(1);

        self::assertSame(
            ['3e Les Rennes', '2e Les Étoiles', '1re Les Lutins'],
            $crawler->filter('.master-slogan-podium__step')->each(static fn (Crawler $step): string => $step->filter('.master-slogan-podium__rank')->text().' '.$step->filter('.master-slogan-podium__team')->text()),
        );
        self::assertSame(['0', '1', '2'], $crawler->filter('.master-slogan-podium__step')->each(static fn (Crawler $step): string => self::reveal($step)));
        self::assertSame('3', self::reveal($crawler->filter('.master-slogan-podium__winner')));
        self::assertSelectorTextContains('.master-slogan-podium__winner', 'Petits mais costauds');
        $members = $crawler->filter('.master-slogan-podium__step--1 .master-slogan-podium__members')->text();
        self::assertStringContainsString('Zoé', $members);
        self::assertStringContainsString('Lina', $members);
    }

    #[TestDox('Deux équipes que rien ne sépare à la 3e place montent toutes deux sur la marche')]
    public function testASharedThirdPlaceShowsBothTeams(): void
    {
        $this->theBalloonBattleIsWonBy('Bob');
        // Lutins 9, Étoiles 7 ; Rennes et Sapins 4, une 2e place et deux 3es chacun.
        $this->theSlogansAreVotedAs([
            'Alice' => ['Les Lutins', 'Les Étoiles', 'Les Sapins'],
            'Zoé' => ['Les Étoiles', 'Les Rennes', 'Les Sapins'],
            'Bob' => ['Les Lutins', 'Les Étoiles', 'Les Rennes'],
            'Inès' => ['Les Lutins', 'Les Sapins', 'Les Rennes'],
        ]);
        $this->opensTheCeremony();

        $crawler = $this->revealsAndLooks(1);

        self::assertSame(
            ['3e Les Sapins', '3e Les Rennes', '2e Les Étoiles', '1re Les Lutins'],
            $crawler->filter('.master-slogan-podium__step')->each(static fn (Crawler $step): string => $step->filter('.master-slogan-podium__rank')->text().' '.$step->filter('.master-slogan-podium__team')->text()),
        );
        self::assertCount(1, $crawler->filter('.master-slogan-podium__winner'));
    }

    #[TestDox('Deux slogans que rien ne sépare à la 1re place s\'écrivent tous deux en grand, ex æquo')]
    public function testASharedFirstPlaceWritesBothSlogans(): void
    {
        $this->theBalloonBattleIsWonBy('Bob');
        $this->theSlogansAreVotedAs([
            'Alice' => ['Les Lutins', 'Les Étoiles', 'Les Sapins'],
            'Bob' => ['Les Étoiles', 'Les Lutins', 'Les Rennes'],
        ]);
        $this->opensTheCeremony();

        $crawler = $this->revealsAndLooks(1);

        self::assertSame(
            ['« Petits mais costauds »', '« On brille ensemble »'],
            $crawler->filter('.master-slogan-podium__winner')->each(static fn (Crawler $winner): string => \trim($winner->text())),
        );
        self::assertSelectorTextContains('.master-slogan-podium__tie', 'Ex æquo');
    }

    #[TestDox('Deux batailles réglées : le survivant de la dernière est le gagnant des gagnants')]
    public function testTheLastBattleCrowns(): void
    {
        $this->theBalloonBattleIsWonBy('Bob');
        $this->theBalloonBattleIsWonBy('Inès', 1);
        $this->theSlogansAreVoted();
        $this->opensTheCeremony();

        self::assertSame('Inès', $this->titles()[3]->winner()?->name);
        self::assertSame('Les Étoiles', $this->titles()[3]->winner()->teamName);
    }

    #[TestDox('Le gagnant des gagnants est le survivant de la bataille, couronné avec son équipe')]
    public function testTheWinnerOfWinnersIsTheBattleSurvivor(): void
    {
        $this->theBalloonBattleIsWonBy('Bob');
        $this->theSlogansAreVoted();
        $this->opensTheCeremony();

        $title = $this->titles()[3];
        self::assertSame('Bob', $title->winner()?->name);
        self::assertSame('Les Sapins', $title->winner()->teamName);

        foreach ([1, 2, 3] as $position) {
            $this->revealsAndLooks($position);
        }

        $this->revealsAndLooks(4);

        self::assertSelectorTextContains('.master-ceremony__title', 'Gagnant des gagnants');
        self::assertSelectorTextContains('.master-survivor__name', 'Bob');
        self::assertSelectorTextContains('.master-survivor__team', 'Les Sapins');
        self::assertSame($this->participant('Bob')->getAvatar(), $title->winner()->avatar);
        self::assertCount(1, $this->client->getCrawler()->filter('.master-survivor__avatar'));
    }

    #[TestDox('Sans bulletin au vote du slogan ni bataille réglée, les deux titres de Noël ne sont pas remis')]
    public function testWithoutTheirGamesTheChristmasTitlesAreLeftOut(): void
    {
        $this->opensTheCeremony();

        self::assertSame(
            [['best_bettor', 1], ['team_champion', 2]],
            \array_map(static fn (DecoratedTitle $title): array => [$title->key, $title->position], $this->titles()),
        );
    }

    /** Une bataille des ballons, au dernier survivant, sans paris, sur le jeu d'équipe de ce rang. */
    private function theBalloonBattleIsWonBy(string $nickname, int $game = 0): void
    {
        $game = $this->teamGames()[$game];
        $game->configure(ScoringMode::LastStanding, false);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $event = $this->event();
        self::getContainer()->get(PublishTeamRound::class)(
            $event,
            self::getContainer()->get(GenerateTeamRound::class)($event, $game->getId()->toRfc4122()),
        );

        $pending = \array_values(\array_filter(self::getContainer()->get(TeamBattleRepository::class)->ofEvent($this->event()), static fn ($battle): bool => $battle->isPending()));
        self::assertCount(1, $pending);
        self::getContainer()->get(DesignateSurvivor::class)($pending[0], $this->participant($nickname));
    }

    /**
     * Les Lutins 9 points ; les Étoiles 7 ; les Rennes et les Sapins 4, que
     * les deuxièmes places départagent : Rennes 2, Sapins 1.
     */
    private function theSlogansAreVoted(): void
    {
        $this->theSlogansAreVotedAs([
            'Alice' => ['Les Lutins', 'Les Sapins', 'Les Étoiles'],
            'Malo' => ['Les Lutins', 'Les Étoiles', 'Les Sapins'],
            'Zoé' => ['Les Étoiles', 'Les Rennes', 'Les Sapins'],
            'Bob' => ['Les Lutins', 'Les Rennes', 'Les Étoiles'],
        ]);
    }

    /**
     * @param array<string, list<string>> $ballots les équipes classées par chaque votant
     */
    private function theSlogansAreVotedAs(array $ballots): void
    {
        self::getContainer()->get(ChangePhase::class)->next($this->event());
        $cast = self::getContainer()->get(CastSloganVote::class);

        foreach ($ballots as $nickname => $teams) {
            $cast($this->event(), $this->participant($nickname), \array_map(fn (string $name): string => $this->team($name)->getId()->toRfc4122(), $teams));
        }
    }

    private function opensTheCeremony(): void
    {
        $phases = self::getContainer()->get(ChangePhase::class);

        while (PhaseKind::Ceremony !== $this->event()->getActivePhase()?->getKind()) {
            $phases->next($this->event());
        }
    }

    private function revealsAndLooks(int $position): Crawler
    {
        $this->as('Olive');
        $this->client->request('GET', '/e/'.$this->code.'/staff');
        $this->client->submitForm('Entrer comme commissaire', ['password' => self::DESK_PASSWORD]);
        $this->client->followRedirect();

        if (MasterView::Ceremony !== $this->event()->getMasterView()) {
            $this->client->request('GET', '/e/'.$this->code.'/desk/screen');
            $this->client->submitForm(MasterView::Ceremony->label());
            $this->client->followRedirect();
        }

        $this->client->request('GET', '/e/'.$this->code.'/desk/ceremony');
        $this->client->submitForm('Révéler le titre suivant', ['position' => $position]);
        $this->client->followRedirect();

        $this->client->getCookieJar()->clear();

        return $this->client->request('GET', '/e/'.$this->code.'/master?t='.self::MASTER_TOKEN);
    }

    /** Le rang d'apparition d'une marche, posé par le gabarit en `--reveal`. */
    private static function reveal(Crawler $node): string
    {
        return (string) \preg_replace('/^--reveal:(\d+)$/', '$1', (string) $node->attr('style'));
    }

    /** @return list<DecoratedTitle> */
    private function titles(): array
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return self::getContainer()->get(CeremonyReaderInterface::class)->titles($this->event());
    }

    /** Le programme et les titres de Noël, posés comme l'assistant les écrit. */
    private function christmasProgramme(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $event = $this->event();
        $positions = [];

        foreach ($event->getPhases() as $phase) {
            if (\in_array($phase->getKind(), [PhaseKind::Duels, PhaseKind::Vote], true)) {
                $positions[$phase->getKind()->value] = $phase->getPosition();
                $event->getPhases()->removeElement($phase);
                $entityManager->remove($phase);
            }
        }

        $entityManager->flush();
        \assert(isset($positions['duels'], $positions['vote']));

        foreach ([[PhaseKind::Slogans, 'Slogans', $positions['duels']], [PhaseKind::SloganVote, 'Vote du slogan', $positions['vote']]] as [$kind, $label, $position]) {
            $phase = new Phase($event, $position, $kind, $label);
            $event->addPhase($phase);
            $entityManager->persist($phase);
        }

        $event->changeRules($event->getRules()->withTitles(self::CHRISTMAS_TITLES));
        $entityManager->flush();
    }

    /** @return list<Game> */
    private function teamGames(): array
    {
        return \array_values(\array_filter(
            self::getContainer()->get(GameRepository::class)->catalogue($this->event()),
            static fn (Game $game): bool => GameFormat::Team === $game->getFormat(),
        ));
    }

    private function team(string $name): Team
    {
        $team = self::getContainer()->get(TeamRepository::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Team::class, $team);

        return $team;
    }

    private function event(): Event
    {
        $event = self::getContainer()->get(EventRepository::class)->findOneBy([]);
        self::assertInstanceOf(Event::class, $event);

        return $event;
    }

    private function participant(string $nickname): Participant
    {
        $participant = self::getContainer()->get(ParticipantRepository::class)->findOneBy(['nickname' => $nickname]);
        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }

    private function as(string $nickname): void
    {
        $this->client->getCookieJar()->clear();

        foreach ($this->phones[$nickname] as $cookie) {
            $this->client->getCookieJar()->set($cookie);
        }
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
        $this->phones[$nickname] = $this->client->getCookieJar()->all();
    }
}
