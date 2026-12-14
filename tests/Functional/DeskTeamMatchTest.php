<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\MasterView;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Core\Service\ProjectScreen;
use App\Module\Teams\Domain\TeamMatchStatus;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Entity\TeamMember;
use App\Module\Teams\Repository\TeamMatchRepository;
use App\Module\Teams\Repository\TeamRepository;
use App\Shared\Realtime\Topic;
use App\Tests\Support\Avatars;
use App\Tests\Support\PublishesTeamRounds;
use App\Tests\Support\SpyHub;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * Le desk du greffier, côté dimanche (MVP-21).
 *
 * On regarde ce qu'un pouce obtient : la liste rangée par numéro, les deux
 * gros boutons, l'écran qui annonce ce que la manche décisive engage, et le
 * conflit quand deux greffiers saisissent le même match.
 *
 * Les règles de la saisie ont déjà leurs tests dans `RecordTeamMatchLegTest` ;
 * ici, c'est l'écran.
 */
final class DeskTeamMatchTest extends WebTestCase
{
    use PublishesTeamRounds;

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

        foreach (['Alice', 'Malo', 'Zoé', 'Lina'] as $nickname) {
            $this->joins($nickname);
            $this->client->getCookieJar()->clear();
        }

        $this->joins('Olive');
        $this->takesTheDesk();

        $this->composes(['Alice', 'Malo'], ['Zoé', 'Lina']);
        $this->reachesTheTeamMatchesPhase();
    }

    #[TestDox('Les matchs portent le titre de leur partie, et mènent aux duels par un lien de tête')]
    public function testTheMatchesCarryTheirPartTitleAndLeadToTheDuels(): void
    {
        $crawler = $this->client->request('GET', $this->matchList());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.header__title', 'Les matchs');
        self::assertSelectorTextContains('.desk-part', 'Duel équipes');

        $link = $crawler->filter('a.desk-part__other');
        self::assertStringContainsString('Duel 1v1', $link->text());
        self::assertSame('/e/'.$this->code.'/desk/scoring', $link->attr('href'));
        self::assertSelectorTextContains('.row__state', 'À venir');
    }

    #[TestDox("Un joueur sans le mot de passe n'atteint pas la saisie des matchs")]
    public function testAPlayerWithoutThePasswordDoesNotReachTheMatchScoring(): void
    {
        $this->client->getCookieJar()->clear();
        $this->joins('Curieuse');

        $this->client->request('GET', $this->matchList());

        self::assertResponseRedirects('/e/'.$this->code.'/staff');
    }

    #[TestDox('La liste range les matchs par numéro, avec le jeu de chacun')]
    public function testTheListOrdersMatchesByNumberWithTheirGame(): void
    {
        $crawler = $this->client->request('GET', $this->matchList());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.header__title', 'Les matchs');
        self::assertSelectorTextContains('.row__nickname', 'Équipe Alice — Équipe Zoé');
        self::assertStringContainsString('Match 1', $crawler->filter('.row__role')->first()->text());
    }

    #[TestDox('Avant le lancement, la feuille d\'un match en manches ne propose que le moment des paris, sans saisie')]
    public function testBeforeItsLaunchALegsMatchOffersOnlyItsBettingMoment(): void
    {
        $crawler = $this->client->request('GET', $this->sheet());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.tally__score', '0 – 0');
        self::assertCount(0, $crawler->filter('.tap'));
        self::assertSame('Ouvrir les paris au mur', \trim($crawler->filter('form[action$="/open-bets"] button')->text()));
    }

    #[TestDox('Paris ouverts, puis fermés d\'un appui : le match en manches est lancé, et la feuille porte les deux gros boutons')]
    public function testOnceLaunchedTheLegsMatchSheetCarriesTheTwoBigButtons(): void
    {
        $this->client->request('POST', $this->sheet().'/open-bets', ['_csrf_token' => $this->token()]);
        $this->client->request('POST', $this->sheet().'/kick-off', ['_csrf_token' => $this->token()]);

        self::assertSame(TeamMatchStatus::Running, $this->match()->getStatus());
        $crawler = $this->client->request('GET', $this->sheet());
        self::assertCount(2, $crawler->filter('.tap'));
        self::assertCount(0, $crawler->filter('form[action$="/kick-off"]'));
    }

    #[TestDox('Une manche saisie fait bouger le score, et le match passe en cours')]
    public function testARecordedLegMovesTheScoreAndStartsTheMatch(): void
    {
        $this->records('Équipe Alice');

        self::assertResponseRedirects($this->sheet());
        $this->client->followRedirect();

        self::assertSelectorTextContains('.tally__score', '1 – 0');

        // Dans la liste, l'état en cours garde son mot à côté du score (#149).
        $this->client->request('GET', $this->matchList().'?tab=running');
        self::assertSelectorTextContains('.row__state', 'En cours · 1–0');
        self::assertSame(TeamMatchStatus::Running, $this->match()->getStatus());
    }

    #[TestDox('La manche décisive passe par un écran qui dit ce qu\'elle engage')]
    public function testTheDecidingLegGoesThroughAScreenThatSaysWhatItCommits(): void
    {
        $this->records('Équipe Alice');
        $this->records('Équipe Alice');

        // Troisième manche gagnante (#148) : le bouton devient un lien vers
        // la confirmation, parce qu'il figerait des points, des jetons et le
        // marché de toute la salle.
        $this->client->request('GET', $this->sheet());
        $this->client->click($this->client->getCrawler()->selectLink('Manche pour')->link());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.verdict__who', 'Équipe Alice gagne');
        self::assertSelectorTextContains('.verdict__score', '3 – 0');
        self::assertSelectorTextContains('.verdict__meta', '+4 pts');
        self::assertSelectorTextContains('.verdict__meta', '+10 jetons à chaque joueur de l\'équipe');
    }

    #[TestDox('Confirmer règle le match, et la feuille annonce le vainqueur')]
    public function testConfirmingSettlesTheMatchAndTheSheetAnnouncesTheWinner(): void
    {
        $this->records('Équipe Alice');
        $this->records('Équipe Alice');
        $this->records('Équipe Alice');

        $this->client->followRedirect();

        self::assertSelectorTextContains('.card__title', 'Équipe Alice gagne');
        self::assertSame(TeamMatchStatus::Settled, $this->match()->getStatus());
    }

    #[TestDox('Le greffier reprend la dernière manche depuis la feuille')]
    public function testTheClerkTakesBackTheLastLegFromTheSheet(): void
    {
        $this->records('Équipe Alice');

        $this->client->request('GET', $this->sheet());
        $this->client->submitForm('Annuler la dernière manche');
        $this->client->followRedirect();

        self::assertSelectorTextContains('.tally__score', '0 – 0');
    }

    #[TestDox('Une saisie fondée sur un écran périmé mène au conflit, pas à une manche')]
    public function testAnEntryBasedOnAStaleScreenLeadsToTheConflictScreen(): void
    {
        // Le greffier a ouvert sa feuille, un autre a saisi avant lui : la
        // version qu'il renvoie n'est plus celle du match.
        $this->records('Équipe Alice');

        $this->client->request('POST', $this->sheet().'/leg', [
            '_csrf_token' => $this->token(),
            'winner' => $this->team('Équipe Zoé')->getId()->toRfc4122(),
            'version' => 1,
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSelectorTextContains('.card__title', 'Ce match a bougé pendant que tu regardais');
        self::assertSame(1, $this->match()->getScoreA());
        self::assertSame(0, $this->match()->getScoreB());
    }

    #[TestDox('Un jeton périmé ne saisit aucune manche')]
    public function testAnExpiredTokenRecordsNoLeg(): void
    {
        $this->client->request('POST', $this->sheet().'/leg', [
            '_csrf_token' => 'au-hasard',
            'winner' => $this->team('Équipe Alice')->getId()->toRfc4122(),
            'version' => $this->match()->getVersion(),
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'Le formulaire a expiré');
        self::assertSame(0, $this->match()->getScoreA());
    }

    #[TestDox('Une équipe étrangère au match ne prend aucune manche')]
    public function testATeamFromOutsideTheMatchTakesNoLeg(): void
    {
        $this->client->request('POST', $this->sheet().'/leg', [
            '_csrf_token' => $this->token(),
            'winner' => '0192c3a4-0000-7000-8000-000000000000',
            'version' => $this->match()->getVersion(),
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'ne joue pas ce match');
    }

    #[TestDox("Un match d'une autre partie ne s'ouvre pas : on repart à la liste")]
    public function testAMatchFromAnotherEventDoesNotOpen(): void
    {
        $this->client->request('GET', $this->matchList().'/0192c3a4-0000-7000-8000-000000000000');

        self::assertResponseRedirects($this->matchList());
    }

    #[TestDox("Tant qu'aucun match n'est réglé, aucun écran ne montre de classement par équipe")]
    public function testNoScreenShowsATeamRankingUntilAMatchIsSettled(): void
    {
        // Le samedi ne doit rien voir changer : des équipes toutes à zéro, ce
        // n'est pas un classement, c'est la liste des équipes (récit 20).
        $this->watchesAsAPlayer();
        $this->client->request('GET', '/e/'.$this->code.'/rankings?tab=teams');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#player-board-individual');
        self::assertSelectorNotExists('#player-board-teams');

        $this->client->request('GET', $this->wall());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#master-ranking');
        self::assertSelectorNotExists('#master-ranking-teams');
    }

    #[TestDox('Un match réglé fait apparaître le classement par équipe, sur le téléphone et sur le mur')]
    public function testASettledMatchBringsTheTeamRankingToThePhoneAndTheWall(): void
    {
        $this->records('Équipe Alice');
        $this->records('Équipe Alice');
        $this->records('Équipe Alice');

        // Le téléphone (récit 18).
        $this->watchesAsAPlayer();
        $this->client->request('GET', '/e/'.$this->code.'/rankings?tab=teams');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#player-board-teams');
        self::assertSelectorTextContains('#player-board-teams', 'Équipe Alice');

        // Et le mur, que la salle regarde (récit 19).
        $this->client->request('GET', $this->wall());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#master-ranking-teams');
        self::assertSelectorTextContains('#master-ranking-teams', 'Équipe Alice');
    }

    #[TestDox('« Match suivant » rend le mur à la file, et ramène à la liste')]
    public function testNextMatchGivesTheWallBackToTheQueueAndLeadsBackToTheList(): void
    {
        $this->settles();

        self::assertTrue($this->event()->isFocusedOnMatch($this->match()->getId()));

        $this->client->request('GET', $this->sheet());
        $this->client->submitForm('Match suivant');

        self::assertResponseRedirects($this->matchList());
        self::assertNull($this->event()->getMasterFocusMatchId());
    }

    #[TestDox('Un second appui sur « Match suivant » ne fait rien de plus')]
    public function testASecondPressOnNextMatchDoesNothingMore(): void
    {
        $this->settles();

        $this->pressesNext();

        // « Rien de plus » se lit sur le hub : le premier appui a relâché et
        // annoncé, le second ne doit plus rien annoncer. Sans cette observation,
        // le test passerait même si le geste n'était pas ciblé, l'accroche étant
        // nulle dans les deux cas.
        SpyHub::forget();

        $this->pressesNext();

        self::assertResponseRedirects($this->matchList());
        self::assertNull($this->event()->getMasterFocusMatchId());
        self::assertSame([], SpyHub::on(Topic::state($this->event()->getId())));
    }

    #[TestDox("« Match suivant » ne libère pas le verdict d'un autre match")]
    public function testNextMatchDoesNotReleaseTheVerdictOfAnotherMatch(): void
    {
        $this->settles();

        // Le mur s'est accroché ailleurs pendant que le greffier gardait sa
        // feuille ouverte : son appui ne doit pas voler le verdict d'un autre.
        $elsewhere = Uuid::v7();
        self::getContainer()->get(ProjectScreen::class)->followMatch($this->event(), $elsewhere);

        $this->pressesNext();

        self::assertTrue($this->event()->isFocusedOnMatch($elsewhere));
    }

    #[TestDox('« Match suivant » ne reprend pas le mur à la vue que le commissaire a posée')]
    public function testNextMatchDoesNotTakeTheWallBackFromTheCommissionerChoice(): void
    {
        $this->settles();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $event = $this->event();
        $event->project(MasterView::Ranking);
        $entityManager->flush();

        $this->pressesNext();

        self::assertSame(MasterView::Ranking, $this->event()->getMasterView());
    }

    #[TestDox('« Match suivant » sans jeton est refusé')]
    public function testNextMatchWithoutATokenIsRefused(): void
    {
        $this->settles();

        $this->client->request('POST', $this->sheet().'/next', ['_csrf_token' => 'faux']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'a expiré');
        self::assertTrue($this->event()->isFocusedOnMatch($this->match()->getId()));
    }

    /** Le match joué jusqu'au verdict, gagné par le premier camp. */
    private function settles(): void
    {
        while (TeamMatchStatus::Settled !== $this->match()->getStatus()) {
            $this->records('Équipe Alice');
        }
    }

    /** L'appui sur « Match suivant », depuis la feuille du match. */
    private function pressesNext(): void
    {
        $this->client->request('POST', $this->sheet().'/next', ['_csrf_token' => $this->token()]);
    }

    /** Le geste du greffier : une manche pour une équipe. */
    private function records(string $team): void
    {
        $this->client->request('POST', $this->sheet().'/leg', [
            '_csrf_token' => $this->token(),
            'winner' => $this->team($team)->getId()->toRfc4122(),
            'version' => $this->match()->getVersion(),
        ]);
    }

    private function match(): TeamMatch
    {
        $matches = self::getContainer()->get(TeamMatchRepository::class)->ofEvent($this->event());
        self::assertCount(1, $matches);

        return $matches[0];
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
     * Le mur, projeté sur le classement : c'est cette vue-là que le dimanche
     * doit gagner une seconde colonne.
     */
    private function wall(): string
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $event = $this->event();
        $event->project(MasterView::Ranking);
        $entityManager->flush();

        return '/e/'.$this->code.'/master?t='.self::MASTER_TOKEN;
    }

    /** Reprendre un téléphone de joueuse : le desk n'est pas un écran de joueur. */
    private function watchesAsAPlayer(): void
    {
        $this->client->getCookieJar()->clear();
        $this->joins('Curieuse');
    }

    private function matchList(): string
    {
        return '/e/'.$this->code.'/desk/matches';
    }

    private function sheet(): string
    {
        return $this->matchList().'/'.$this->match()->getId()->toRfc4122();
    }

    /** Le jeton que la feuille vient de rendre, tel qu'un navigateur le renverrait. */
    private function token(): string
    {
        $value = $this->client->request('GET', $this->sheet())
            ->filter('input[name="_csrf_token"]')->first()->attr('value');
        self::assertIsString($value);

        return $value;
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

    /** Le programme jusqu'au dimanche matin : c'est l'activation qui génère. */
    private function reachesTheTeamMatchesPhase(): void
    {
        $event = $this->event();
        $phases = self::getContainer()->get(ChangePhase::class);
        $phases->start($event);

        while (PhaseKind::TeamMatches !== $event->getActivePhase()?->getKind()) {
            $phases->next($event);
        }

        // Le dimanche ne pose plus rien à l'activation : les matchs naissent à
        // la publication d'un tour d'équipes (#148).
        self::publishTeamRounds($event);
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
