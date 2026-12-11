<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Admin\Service\ExportEvent;
use App\Module\Core\Domain\MasterView;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Core\Service\ProjectScreen;
use App\Module\Core\Service\WithdrawParticipant;
use App\Module\Teams\Contract\RankedSlogan;
use App\Module\Teams\Contract\SloganVoteReaderInterface;
use App\Module\Teams\Domain\Exception\InvalidTeam;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Repository\TeamRepository;
use App\Module\Teams\Service\ComposeTeams;
use App\Module\Teams\Service\WriteSlogan;
use App\Shared\Realtime\Topic;
use App\Tests\Support\Avatars;
use App\Tests\Support\SpyHub;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\Mercure\Update;

/**
 * Le vote du slogan (#280) : chaque joueur classe les slogans des autres
 * équipes 3 · 2 · 1, jamais le sien ; le mur montre les slogans et le nombre
 * de votants, jamais qui mène ; la clôture dépouille sans rien révéler.
 *
 * Le programme est celui de l'Olympiade de Noël : Slogans, Matchs d'équipe,
 * Vote du slogan, Cérémonie. Quatre équipes de deux.
 */
final class SloganVoteTest extends WebTestCase
{
    private const string MASTER_TOKEN = 'jeton-de-l-ecran-maitre';

    private const string DESK_PASSWORD = 'change-moi';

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

        $this->code = self::getContainer()->get(OlympiadeFixtures::class)->load()->getJoinCode()->value;
        $this->christmasProgramme();

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();

        // Olive tient le desk ; Curieuse n'a pas d'équipe. Toutes deux votent.
        foreach ([...\array_merge(...\array_values(self::ROSTERS)), 'Curieuse', 'Olive'] as $nickname) {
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

        // Les matchs d'équipe : le vote n'est pas encore ouvert. Chaque test
        // l'ouvre, sauf ceux qui regardent l'avant.
        $phases->next($this->event());
    }

    #[TestDox('Le bulletin d\'un membre propose les trois slogans des autres équipes, et montre le sien grisé')]
    public function testTheBallotOffersTheOtherTeamsSlogans(): void
    {
        $this->opensTheVote();
        $crawler = $this->opensTheBallot('Alice');

        self::assertResponseIsSuccessful();
        $offered = $crawler->filter('#slogan-vote-first option')->each(static fn ($option): string => $option->text());
        self::assertSame(['Choisis un slogan', 'Petits mais costauds', 'Toujours verts', 'On brille ensemble'], $offered);
        self::assertSelectorTextContains('.vote__game--own', 'Les rennes ne reculent jamais');
    }

    #[TestDox('Un joueur classe les trois slogans ; il réécrit son bulletin tant que le vote est ouvert')]
    public function testAPlayerVotesAndRewritesHisBallot(): void
    {
        $this->opensTheVote();
        $this->votes('Alice', ['Les Lutins', 'Les Sapins', 'Les Étoiles']);
        self::assertResponseRedirects('/e/'.$this->code.'/slogan-vote');

        $this->votes('Alice', ['Les Étoiles', 'Les Lutins', 'Les Sapins']);

        $crawler = $this->opensTheBallot('Alice');
        self::assertSame($this->teamId('Les Étoiles'), $crawler->filter('#slogan-vote-first option[selected]')->attr('value'));
        self::assertSame(
            [['Les Étoiles', 3], ['Les Lutins', 2], ['Les Sapins', 1], ['Les Rennes', 0]],
            \array_map(static fn (RankedSlogan $slogan): array => [$slogan->teamName, $slogan->points], $this->ranking()),
        );
    }

    #[TestDox('Le slogan de son équipe est refusé, et un bulletin incomplet aussi')]
    public function testOwnSloganAndIncompleteBallotAreRefused(): void
    {
        $this->opensTheVote();
        $crawler = $this->opensTheBallot('Alice');
        $form = $crawler->filter('#slogan-vote-form')->form();
        $form->setValues(['first' => $this->teamId('Les Lutins'), 'second' => $this->teamId('Les Sapins')]);
        // Le slogan de son équipe n'est pas dans la liste : on le force,
        // comme le ferait un formulaire trafiqué.
        $third = $form->get('third');
        self::assertInstanceOf(ChoiceFormField::class, $third);
        $third->disableValidation()->setValue($this->teamId('Les Rennes'));
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'Tu ne votes pas pour le slogan de ton équipe');

        $this->votes('Alice', ['Les Lutins', 'Les Sapins']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'Classe les 3 slogans');
        self::assertSame([], $this->ranking());
    }

    #[TestDox('Le dépouillement additionne 3 · 2 · 1 et départage aux premières places')]
    public function testTheTallyAddsUpAndBreaksTiesOnFirstPlaces(): void
    {
        $this->opensTheVote();
        // Lutins : 3 + 3 + 1 = 7, deux premières ; Étoiles : 2 + 2 + 3 = 7, une.
        // Rennes : 1 + 1 + 3 = 5, une première ; Sapins : 1 + 2 + 2 = 5, aucune.
        $this->votes('Alice', ['Les Lutins', 'Les Étoiles', 'Les Sapins']);
        $this->votes('Bob', ['Les Lutins', 'Les Étoiles', 'Les Rennes']);
        $this->votes('Zoé', ['Les Étoiles', 'Les Sapins', 'Les Rennes']);
        $this->votes('Inès', ['Les Rennes', 'Les Sapins', 'Les Lutins']);

        self::assertSame(
            [['Les Lutins', 7, 1], ['Les Étoiles', 7, 2], ['Les Rennes', 5, 3], ['Les Sapins', 5, 4]],
            \array_map(static fn (RankedSlogan $slogan): array => [$slogan->teamName, $slogan->points, $slogan->rank], $this->ranking()),
        );

        // L'export garde le dépouillement, places reçues par équipe, sans les votants.
        /** @var list<array{phase: string, ranks: array<string, list<int>>}> $ballots */
        $ballots = self::getContainer()->get(ExportEvent::class)($this->event())['sloganBallots'];
        self::assertSame('Vote du slogan', $ballots[0]['phase']);
        $lutins = $ballots[0]['ranks'][$this->teamId('Les Lutins')];
        \sort($lutins);
        self::assertSame([1, 1, 3], $lutins);
    }

    #[TestDox('Le mur montre les slogans en lice et le nombre de votants, jamais qui mène')]
    public function testTheWallNeverShowsWhoLeads(): void
    {
        $this->opensTheVote();
        self::assertSame(MasterView::SloganVote, $this->event()->getMasterView());

        $this->votes('Alice', ['Les Lutins', 'Les Sapins', 'Les Étoiles']);
        $this->votes('Bob', ['Les Lutins', 'Les Étoiles', 'Les Rennes']);

        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', '/e/'.$this->code.'/master?t='.self::MASTER_TOKEN);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.master-grid__meta', '2 votes sur 10');
        self::assertSame(\array_values(self::SLOGANS), $crawler->filter('.master-slogan-text')->each(static fn ($slogan): string => \trim($slogan->text(), ' «»')));
        self::assertStringNotContainsString('points', $crawler->filter('main')->text());
    }

    #[TestDox('À l\'ouverture du vote, les slogans sont figés : ni un membre ni le desk ne les changent')]
    public function testTheSlogansAreFrozen(): void
    {
        // Malo a ouvert l'onglet pendant les matchs : le formulaire y est.
        $this->as('Malo');
        $form = $this->client->request('GET', '/e/'.$this->code.'/slogan')->filter('form.push')->form();

        $this->opensTheVote();

        // Envoyé après l'ouverture du vote, il est refusé.
        $this->client->submit($form, ['slogan' => 'Trop tard']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(self::SLOGANS['Les Rennes'], $this->team('Les Rennes')->getSlogan());

        // Rechargé, l'onglet montre le slogan sans formulaire.
        $crawler = $this->client->request('GET', '/e/'.$this->code.'/slogan');
        self::assertSelectorTextContains('.card__text', 'les slogans sont figés');
        self::assertCount(0, $crawler->filter('form[method="post"]'));

        $this->expectException(InvalidTeam::class);
        $this->expectExceptionMessage('Le vote du slogan est ouvert : les slogans sont figés.');

        self::getContainer()->get(WriteSlogan::class)->byDesk($this->team('Les Rennes'), 'Trop tard');
    }

    #[TestDox('Le vote clos, le bulletin ne se dépose plus, et le dépouillement reste le même')]
    public function testAClosedVoteRefusesBallots(): void
    {
        $this->opensTheVote();
        $this->votes('Alice', ['Les Lutins', 'Les Sapins', 'Les Étoiles']);
        $form = $this->opensTheBallot('Bob')->filter('#slogan-vote-form')->form();
        self::getContainer()->get(ChangePhase::class)->next($this->event());

        $this->client->submit($form, ['first' => $this->teamId('Les Lutins'), 'second' => $this->teamId('Les Rennes'), 'third' => $this->teamId('Les Étoiles')]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'Le vote du slogan n\'est pas ouvert.');
        self::assertSelectorTextContains('.card__title', 'Le vote du slogan est clos.');
        self::assertSame('Les Lutins', $this->ranking()[0]->teamName);
        self::assertSame(3, $this->ranking()[0]->points);
    }

    #[TestDox('Au desk, le guide du vote compte les bulletins et rappelle que le résultat reste secret')]
    public function testTheDeskGuideCountsTheBallots(): void
    {
        $this->opensTheVote();
        $this->votes('Alice', ['Les Lutins', 'Les Sapins', 'Les Étoiles']);

        $this->as('Olive');
        $this->client->request('GET', '/e/'.$this->code.'/staff');
        $this->client->submitForm('Entrer comme commissaire', ['password' => self::DESK_PASSWORD]);
        $this->client->followRedirect();
        $crawler = $this->client->request('GET', '/e/'.$this->code.'/desk/direction');

        $guide = $crawler->filter('body')->text();
        self::assertStringContainsString('Faire voter la salle', $guide);
        self::assertStringContainsString('1 bulletin sur 10', $guide);
        self::assertStringContainsString('Le meilleur slogan reste secret jusqu\'à la cérémonie', $guide);
    }

    #[TestDox('Pendant le vote, l\'onglet Vote du téléphone mène au bulletin du slogan')]
    public function testTheVoteTabLeadsToTheSloganBallot(): void
    {
        $this->opensTheVote();
        $this->as('Curieuse');
        $crawler = $this->client->request('GET', '/e/'.$this->code.'/rankings');

        self::assertCount(1, $crawler->filter('.nav a[href="/e/'.$this->code.'/slogan-vote"]'));
        self::assertCount(1, $crawler->filter('a.vote-call[href="/e/'.$this->code.'/slogan-vote"]'));
    }

    #[TestDox('Avant l\'ouverture du vote, la vue du mur choisie par le desk ne montre aucun slogan')]
    public function testBeforeTheVoteTheWallKeepsTheSlogansHidden(): void
    {
        self::getContainer()->get(ProjectScreen::class)($this->event(), MasterView::SloganVote);

        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', '/e/'.$this->code.'/master?t='.self::MASTER_TOKEN);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.master-slogan-text'));
        self::assertSelectorTextContains('.master-empty', 'Les slogans se découvrent à l\'ouverture du vote.');

        foreach (self::SLOGANS as $slogan) {
            self::assertStringNotContainsString($slogan, $crawler->filter('main')->text());
        }
    }

    #[TestDox('Le vote ne s\'ouvre pas avec un seul slogan déposé')]
    public function testTheVoteNeedsTwoSlogans(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->getConnection()->executeStatement('UPDATE team_team SET slogan = NULL WHERE name <> :name', ['name' => 'Les Rennes']);
        $entityManager->clear();

        $phases = self::getContainer()->get(ChangePhase::class);
        $vote = $this->event()->getPhaseAfter($this->event()->getActivePhase() ?? throw new \LogicException('Aucune phase active.'));
        self::assertInstanceOf(Phase::class, $vote);

        self::assertSame(
            'Le vote du slogan départage au moins deux slogans, et un seul est déposé : fais-les écrire avant d\'ouvrir le vote.',
            $phases->refusalToOpen($this->event(), $vote),
        );
    }

    #[TestDox('Un joueur sans équipe classe trois slogans sur quatre ; un spectateur et un joueur retiré ne votent pas')]
    public function testWhoMayVote(): void
    {
        $this->opensTheVote();

        $this->votes('Curieuse', ['Les Sapins', 'Les Rennes', 'Les Lutins']);
        self::assertResponseRedirects('/e/'.$this->code.'/slogan-vote');

        $this->joins('Badaud', 'spectator');
        $form = $this->opensTheBallot('Badaud')->filter('#slogan-vote-form')->form();
        $this->client->submit($form, ['first' => $this->teamId('Les Sapins'), 'second' => $this->teamId('Les Rennes'), 'third' => $this->teamId('Les Lutins')]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'Le vote du slogan est celui des joueurs.');

        $form = $this->opensTheBallot('Zoé')->filter('#slogan-vote-form')->form();
        self::getContainer()->get(WithdrawParticipant::class)($this->participant('Zoé'));
        $this->client->submit($form, ['first' => $this->teamId('Les Sapins'), 'second' => $this->teamId('Les Rennes'), 'third' => $this->teamId('Les Étoiles')]);
        self::assertResponseStatusCodeSame(422);

        self::assertSame(
            [['Les Sapins', 3], ['Les Rennes', 2], ['Les Lutins', 1], ['Les Étoiles', 0]],
            \array_map(static fn (RankedSlogan $slogan): array => [$slogan->teamName, $slogan->points], $this->ranking()),
        );
    }

    #[TestDox('Pendant le vote, le desk ne déplace plus un joueur : ses points iraient à son nouveau slogan')]
    public function testTheTeamsAreFrozenDuringTheVote(): void
    {
        $this->opensTheVote();

        $this->expectException(InvalidTeam::class);
        $this->expectExceptionMessage('Le vote du slogan est ouvert : les équipes ne changent plus.');

        self::getContainer()->get(ComposeTeams::class)->assign($this->event(), $this->participant('Curieuse'), $this->team('Les Rennes'));
    }

    #[TestDox('Un bulletin déposé repousse le mur, qui recompte les votants')]
    public function testABallotRepaintsTheWall(): void
    {
        $this->opensTheVote();
        SpyHub::forget();

        $this->votes('Alice', ['Les Lutins', 'Les Sapins', 'Les Étoiles']);

        $pushed = \implode('', \array_map(static fn (Update $update): string => $update->getData(), SpyHub::on(Topic::state($this->event()->getId()))));
        self::assertStringContainsString('1 vote sur 10', $pushed);
    }

    private function opensTheVote(): void
    {
        self::getContainer()->get(ChangePhase::class)->next($this->event());
    }

    /** Le programme de Noël : Slogans, Matchs d'équipe, Vote du slogan, Cérémonie. */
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

        $entityManager->flush();
    }

    /**
     * @param list<string> $teams du meilleur slogan au moins bon
     */
    private function votes(string $nickname, array $teams): void
    {
        $form = $this->opensTheBallot($nickname)->filter('#slogan-vote-form')->form();
        $values = [];

        foreach (['first', 'second', 'third'] as $index => $slot) {
            $values[$slot] = isset($teams[$index]) ? $this->teamId($teams[$index]) : '';
        }

        $this->client->submit($form, $values);
    }

    private function opensTheBallot(string $nickname): Crawler
    {
        $this->as($nickname);

        return $this->client->request('GET', '/e/'.$this->code.'/slogan-vote');
    }

    /** @return list<RankedSlogan> */
    private function ranking(): array
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return self::getContainer()->get(SloganVoteReaderInterface::class)->ranking($this->event());
    }

    private function teamId(string $name): string
    {
        return $this->team($name)->getId()->toRfc4122();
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

    private function joins(string $nickname, string $role = 'player'): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'nickname' => $nickname,
            'avatar' => Avatars::next(),
            'role' => $role,
        ]);
        $this->client->followRedirect();
        $this->phones[$nickname] = $this->client->getCookieJar()->all();
    }
}
