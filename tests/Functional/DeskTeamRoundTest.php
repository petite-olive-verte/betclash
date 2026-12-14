<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamMember;
use App\Module\Teams\Entity\TeamRound;
use App\Module\Teams\Repository\TeamMatchRepository;
use App\Module\Teams\Repository\TeamRoundRepository;
use App\Module\Teams\Service\UnplayedTeamGames;
use App\Tests\Support\Avatars;
use App\Tests\Support\SpyHub;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

/**
 * Les tours du dimanche au desk du commissaire (#148) : choisir le jeu
 * d'équipe du tour, relire, publier.
 *
 * Les règles de la rotation et des deux services ont leurs tests ailleurs
 * (`RoundRobinTest`, `TeamRoundTest`). Ici, ce sont les gestes de l'écran
 * qu'on regarde.
 */
final class DeskTeamRoundTest extends WebTestCase
{
    private const string PASSWORD = 'change-moi';

    private KernelBrowser $client;

    private string $code;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        SpyHub::forget();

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

        foreach (['Alice', 'Bob', 'Chloé'] as $nickname) {
            $this->joins($nickname);
            $this->client->getCookieJar()->clear();
        }

        // Le téléphone qui reste en main est celui du commissaire.
        $this->joins('David');
    }

    #[TestDox('Le dimanche, la section Les tours propose de générer un tour d\'équipes')]
    public function testOnSundayTheRoundsSectionOffersToGenerateATeamRound(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob', 'Chloé', 'David');
        $this->takesTheDesk();

        $crawler = $this->client->request('GET', '/e/'.$this->code.'/desk');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.header__title', 'Les tours');
        self::assertSelectorTextContains('.header__meta', '0 tour d\'équipes publié · 6 jeux à jouer');
        self::assertSelectorTextContains('.list__empty', 'Aucun tour d\'équipes publié');
        self::assertSelectorExists('button:contains("Générer le tour 1")');

        // Les six jeux du catalogue qui se jouent en équipe, dans son ordre.
        self::assertSame(
            \array_map(
                static fn ($game): string => $game->name,
                self::getContainer()->get(CatalogueReaderInterface::class)->forTeams($this->event()),
            ),
            $crawler->filter('.picks .pick__name')->each(static fn (Crawler $option): string => $option->text()),
        );

        // La section garde sa place au menu du desk.
        self::assertSelectorTextContains('.desk-nav__tile--current', 'Les tours');
    }

    #[TestDox('Le dimanche, « Duel équipes » s\'ouvre d\'abord, et l\'onglet « Duel 1v1 » rend les tours du samedi')]
    public function testOnSundayTheTeamTabOpensFirstAndTheOneVersusOneTabGivesBackSaturday(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob');
        $this->takesTheDesk();

        $this->client->request('GET', '/e/'.$this->code.'/desk');
        self::assertSelectorTextContains('.tab--on', 'Duel équipes');

        $this->client->request('GET', '/e/'.$this->code.'/desk?part=duel');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.tab--on', 'Duel 1v1');
        // Le samedi est clos : ses tours se relisent, sans geste à offrir, et
        // la page dit pourquoi.
        self::assertSelectorTextContains('.header__meta', '0 tour publié');
        self::assertSelectorNotExists('button:contains("Générer le tour")');
        self::assertSelectorTextContains('.card__note', 'La phase « Samedi — duels » est close : on n\'y publie plus de tour.');

        // Et un envoi forgé, avec un jeton valide pris sur l'onglet d'équipes,
        // est refusé par la génération elle-même : rien n'entre en session.
        $crawler = $this->client->request('GET', '/e/'.$this->code.'/desk');
        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value') ?? '';

        $this->client->request('POST', '/e/'.$this->code.'/desk/round', ['_csrf_token' => $token]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'La phase « Samedi — duels » est close');
    }

    #[TestDox('Tant que le dimanche n\'a pas commencé, la section montre les tours du samedi')]
    public function testUntilSundayHasBegunTheSectionShowsTheSaturdayRounds(): void
    {
        self::getContainer()->get(ChangePhase::class)->start($this->event());
        $this->takesTheDesk();

        $this->client->request('GET', '/e/'.$this->code.'/desk');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.header__meta', '0 tour publié · 8 jeux à jouer');
    }

    #[TestDox('Générer mène à l\'aperçu, sans rien publier')]
    public function testGeneratingLeadsToThePreviewWithoutPublishingAnything(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob', 'Chloé', 'David');
        $this->takesTheDesk();

        $this->client->request('GET', '/e/'.$this->code.'/desk');
        $this->client->submitForm('Générer le tour 1');

        self::assertResponseRedirects('/e/'.$this->code.'/desk/team-round/preview');
        $crawler = $this->client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.header__title', 'Tour 1 — aperçu');
        self::assertSelectorTextContains('.header__meta', $this->firstGameName().' · 2 matchs à la suite');
        self::assertSame(
            ['Équipe Alice — Équipe David', 'Équipe Bob — Équipe Chloé'],
            $crawler->filter('.row__nickname')->each(static fn (Crawler $row): string => \trim($row->text())),
        );
        self::assertStringContainsString('Passage 1', $crawler->filter('.row__role--under')->text());
        self::assertSelectorNotExists('.notice');
        self::assertSame([], $this->rounds());
        self::assertSame([], self::getContainer()->get(TeamMatchRepository::class)->ofEvent($this->event()));
    }

    #[TestDox('À nombre impair d\'équipes, l\'aperçu nomme celle qui se repose')]
    public function testWithAnOddNumberOfTeamsThePreviewNamesTheOneThatRests(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob', 'Chloé');
        $this->takesTheDesk();
        $this->generates(1);

        self::assertSelectorTextContains('.notice', 'Équipe Alice se repose ce tour-ci.');
        self::assertSelectorTextContains('.header__meta', '1 match à la suite');
        self::assertSelectorTextContains('.row__nickname', 'Équipe Bob — Équipe Chloé');
    }

    #[TestDox('L\'aperçu déclare les équipes qui se retrouvent, plutôt que de le taire')]
    public function testThePreviewDeclaresTheTeamsThatMeetAgain(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob');
        $this->takesTheDesk();

        // Deux équipes : le cercle n'a qu'un tour, et le deuxième jeu les
        // oppose à nouveau.
        $this->publishes(1);
        $this->generates(2);

        self::assertSelectorTextContains('.notice', '1 match entre équipes qui se sont déjà rencontrées');
        self::assertSelectorTextContains('.row__role--under', 'Passage 1 · revanche');
    }

    #[TestDox('L\'aperçu survit à un aller-retour par la liste des tours')]
    public function testThePreviewSurvivesARoundTripThroughTheRoundList(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob', 'Chloé', 'David');
        $this->takesTheDesk();
        $this->generates(1);

        $this->client->request('GET', '/e/'.$this->code.'/desk');

        self::assertResponseIsSuccessful();
        // Tant qu'un aperçu attend, la liste mène à lui : on en compose un
        // autre en l'abandonnant d'abord, depuis l'aperçu.
        self::assertSelectorTextContains('.button', "Reprendre l'aperçu du tour 1");
        self::assertSelectorNotExists('button:contains("Générer le tour")');
    }

    #[TestDox('Abandonner l\'aperçu ne laisse aucune trace, et le desk propose d\'en générer un autre')]
    public function testAbandoningThePreviewLeavesNoTraceAndOffersToGenerateAnother(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob', 'Chloé', 'David');
        $this->takesTheDesk();
        $this->generates(1);

        $this->client->submitForm('Abandonner l\'aperçu');

        self::assertResponseRedirects('/e/'.$this->code.'/desk');
        $this->client->followRedirect();

        // Rien n'est publié, et le choix du jeu revient : le commissaire peut
        // en prendre un autre (récit 13).
        self::assertSelectorNotExists('a:contains("Reprendre l\'aperçu")');
        self::assertSelectorExists('button:contains("Générer le tour 1")');
        self::assertSame([], $this->rounds());

        $other = self::getContainer()->get(UnplayedTeamGames::class)->of($this->event())[1];
        $this->client->submitForm('Générer le tour 1', ['game' => $other->id->toRfc4122()]);
        $this->client->followRedirect();

        self::assertSelectorTextContains('.header__meta', $other->name);
    }

    #[TestDox('Publier pose le tour et ses matchs ; leurs marchés attendent le moment des paris')]
    public function testPublishingLaysDownTheRoundAndItsMatchesWithoutMarkets(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob', 'Chloé', 'David');
        $this->takesTheDesk();
        $game = $this->firstGameName();
        $this->generates(1);

        $this->client->submitForm('Publier le tour 1');

        self::assertResponseRedirects('/e/'.$this->code.'/desk');
        $this->client->followRedirect();

        self::assertSelectorTextContains('.header__meta', '1 tour d\'équipes publié · 5 jeux à jouer');
        self::assertSelectorTextContains('.row__nickname', 'Tour 1');
        // Le jeu du tour, sous son numéro (#166).
        self::assertSelectorTextContains('.row__sub', $game);
        self::assertSelectorTextContains('.row__role', '2 matchs · Publié');
        self::assertCount(1, $this->rounds());
        self::assertCount(2, self::getContainer()->get(TeamMatchRepository::class)->ofEvent($this->event()));
        self::assertCount(0, self::getContainer()->get(MarketRepository::class)->findAll());

        // L'aperçu consommé, le desk propose le tour suivant, sans le jeu joué.
        self::assertSelectorTextContains('button', 'Générer le tour 2');
        self::assertNotContains($game, $this->client->getCrawler()->filter('.picks .pick__name')->each(
            static fn (Crawler $option): string => $option->text(),
        ));
        self::assertSelectorExists('a:contains("Saisir les manches")');
    }

    #[TestDox('Un aperçu publié ne se republie pas au rechargement')]
    public function testAPublishedPreviewIsNotRepublishedOnReload(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob', 'Chloé', 'David');
        $this->takesTheDesk();
        $this->publishes(1);

        $this->client->request('POST', '/e/'.$this->code.'/desk/team-round/publish', [
            '_csrf_token' => 'peu importe',
        ]);

        self::assertResponseRedirects('/e/'.$this->code.'/desk');
        self::assertCount(1, $this->rounds());
    }

    #[TestDox('Un formulaire sans jeton valide ne génère rien')]
    public function testAFormWithoutAValidTokenGeneratesNothing(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob', 'Chloé', 'David');
        $this->takesTheDesk();

        $this->client->request('POST', '/e/'.$this->code.'/desk/team-round', ['_csrf_token' => 'au-hasard']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'expiré');
        self::assertSame([], $this->rounds());
    }

    #[TestDox('Un aperçu qu\'on n\'a pas composé ramène à la liste')]
    public function testAPreviewThatWasNeverComposedLeadsBackToTheList(): void
    {
        $this->opensSunday();
        $this->takesTheDesk();

        $this->client->request('GET', '/e/'.$this->code.'/desk/team-round/preview');

        self::assertResponseRedirects('/e/'.$this->code.'/desk');
    }

    #[TestDox('Un jeu déjà joué en équipe est refusé avec son motif, en 422')]
    public function testAGameAlreadyPlayedInTeamIsRefusedWithItsReason(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob', 'Chloé', 'David');
        $this->takesTheDesk();
        $this->publishes(1);

        $this->posts($this->rounds()[0]->getGameId()->toRfc4122());

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'Ce jeu a déjà été joué en équipe');
        self::assertCount(1, $this->rounds());
    }

    #[TestDox('Sans deux équipes, la section dit pourquoi elle ne propose pas de générer')]
    public function testWithoutTwoTeamsTheSectionSaysWhyItOffersNoGeneration(): void
    {
        $this->opensSunday();
        $this->composes('Alice');
        $this->takesTheDesk();

        $this->client->request('GET', '/e/'.$this->code.'/desk');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('button:contains("Générer le tour")');
        self::assertSelectorTextContains('.card__note', 'Il faut au moins deux équipes pour générer un tour, et il y en a 1.');
    }

    #[TestDox('La section dit ce qui bloque dans l\'ordre du refus : le catalogue avant les équipes')]
    public function testTheSectionSaysWhatBlocksInTheOrderOfTheRefusal(): void
    {
        $this->opensSunday();
        $this->composes('Alice');

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->getConnection()->executeStatement("UPDATE game_game SET status = 'retired' WHERE format = 'team'");
        $entityManager->clear();

        $this->takesTheDesk();
        $this->client->request('GET', '/e/'.$this->code.'/desk');

        // `GenerateTeamRound` regarde le jeu avant les équipes : l'écran
        // annonce le refus que le bouton rencontrerait.
        self::assertSelectorTextContains('.card__note', 'Aucun jeu d\'équipe n\'est retenu au catalogue');
    }

    #[TestDox('Une fois la phase du dimanche close, la section garde ses tours et ne propose plus rien')]
    public function testOnceTheSundayPhaseIsClosedTheSectionKeepsItsRoundsAndOffersNothing(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob', 'Chloé', 'David');
        $this->takesTheDesk();
        $this->publishes(1);

        self::getContainer()->get(ChangePhase::class)->next($this->event());

        $this->client->request('GET', '/e/'.$this->code.'/desk');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.row__nickname', 'Tour 1');
        self::assertSelectorNotExists('button:contains("Générer le tour")');
        self::assertSelectorTextContains('.card__note', 'est close : on n\'y publie plus de tour.');
    }

    private function generates(int $number): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/desk');
        $this->client->submitForm('Générer le tour '.$number);
        $this->client->followRedirect();
    }

    /** Un tour composé puis publié, et l'écran des tours relu derrière. */
    private function publishes(int $number): void
    {
        $this->generates($number);
        $this->client->submitForm('Publier le tour '.$number);
        $this->client->followRedirect();
    }

    /** Le formulaire du desk, reposté depuis l'écran courant avec son jeton. */
    private function posts(string $gameId): void
    {
        $token = $this->client->getCrawler()->filter('input[name="_csrf_token"]')->attr('value') ?? '';

        $this->client->request('POST', '/e/'.$this->code.'/desk/team-round', [
            '_csrf_token' => $token,
            'game' => $gameId,
        ]);
    }

    /** Le premier jeu d'équipe de la liste : celui que le formulaire propose par défaut. */
    private function firstGameName(): string
    {
        return self::getContainer()->get(UnplayedTeamGames::class)->of($this->event())[0]->name;
    }

    private function opensSunday(): void
    {
        $event = $this->event();
        $phases = self::getContainer()->get(ChangePhase::class);
        $phases->start($event);

        while (PhaseKind::TeamMatches !== $event->getActivePhase()?->getKind()) {
            $phases->next($event);
        }
    }

    /** Le commissaire pose les équipes, capitaines seuls (MVP-20). */
    private function composes(string ...$captains): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $event = $this->event();
        $seed = 1;

        foreach ($captains as $nickname) {
            $captain = self::getContainer()->get(ParticipantRepository::class)->findOneBy(['nickname' => $nickname]);
            self::assertInstanceOf(Participant::class, $captain);

            $team = new Team($event, $captain, $seed);
            $entityManager->persist($team);
            $entityManager->persist(new TeamMember($team, $captain));
            ++$seed;
        }

        $entityManager->flush();
    }

    /** @return list<TeamRound> */
    private function rounds(): array
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return self::getContainer()->get(TeamRoundRepository::class)->of($this->event());
    }

    private function event(): Event
    {
        $event = self::getContainer()->get(EventRepository::class)->findOneByJoinCode(JoinCode::fromString($this->code));
        self::assertInstanceOf(Event::class, $event);

        return $event;
    }

    private function takesTheDesk(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/staff');
        $this->client->submitForm('Entrer comme commissaire', ['password' => self::PASSWORD]);
        $this->client->followRedirect();
    }

    private function joins(string $nickname): void
    {
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'nickname' => $nickname,
            'avatar' => Avatars::next(),
            'role' => 'player',
        ]);
        $this->client->followRedirect();
    }
}
