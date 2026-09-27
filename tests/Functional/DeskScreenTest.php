<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\MasterView;
use App\Module\Core\Entity\Event;
use App\Module\Core\Repository\EventRepository;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Service\GenerateRound;
use App\Module\Duels\Service\PublishRound;
use App\Shared\Realtime\Topic;
use App\Tests\Support\ChoosesTheGameOfTheRound;
use App\Tests\Support\SpyHub;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * L'onglet « Écran » du desk (MVP-18, doc/14-design-brief.md §6.14) : le seul
 * endroit d'où l'on choisit ce que le vidéoprojecteur montre.
 *
 * On observe l'effet là où il compte — sur ce que le mur rend ensuite, et sur
 * ce qui part vers lui par Mercure — plutôt qu'en relisant une colonne.
 */
final class DeskScreenTest extends WebTestCase
{
    use ChoosesTheGameOfTheRound;

    use StartsTheGame;

    private const string PASSWORD = 'change-moi';

    private const string TOKEN = 'jeton-de-l-ecran-maitre';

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

        $this->joins('David');
    }

    #[TestDox("Un joueur sans le mot de passe n'atteint pas l'onglet Écran")]
    public function testAPlayerWithoutThePasswordDoesNotReachTheScreenTab(): void
    {
        $this->client->request('GET', $this->url());

        self::assertResponseRedirects('/e/'.$this->code.'/staff');
    }

    #[TestDox('Le desk propose les quatre vues, et dit celle qui est au mur')]
    public function testTheDeskOffersTheFourViewsAndSaysWhichIsOnTheWall(): void
    {
        $this->takesTheDesk();

        $crawler = $this->client->request('GET', $this->url());

        self::assertResponseIsSuccessful();
        // Les quatre vues, plus le choix « le duel du moment » qui rend la
        // main à la règle d'élection.
        self::assertCount(\count(MasterView::cases()) + 1, $crawler->filter('.screen-choice'));
        self::assertSelectorTextContains('.screen-choice--current', 'Le lobby');
    }

    #[TestDox('Choisir une vue la met au mur')]
    public function testChoosingAViewPutsItOnTheWall(): void
    {
        $this->takesTheDesk();
        $this->publishARound();

        $this->chooses(MasterView::Round);

        self::assertSame(MasterView::Round, $this->event()->getMasterView());

        // Le mur, qui est un autre navigateur, la trouve en arrivant.
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/e/'.$this->code.'/master?t='.self::TOKEN);

        self::assertSelectorTextContains('.master-grid__title', 'Tour 1');
    }

    #[TestDox('Changer de vue pousse le mur, et rien qui recharge les téléphones')]
    public function testChangingTheViewPushesTheWallAndNothingThatReloadsThePhones(): void
    {
        $this->takesTheDesk();
        $this->publishARound();
        SpyHub::forget();

        $this->chooses(MasterView::Ranking);

        $published = SpyHub::on(Topic::state($this->event()->getId()));
        self::assertCount(1, $published);

        $stream = $published[0]->getData();
        self::assertFalse($published[0]->isPrivate());
        self::assertStringContainsString('<turbo-stream action="replace" target="master-view">', $stream);
        // Trente téléphones écoutent ce canal : un rechargement les emporterait
        // tous, et détruirait la saisie d'une mise en cours.
        self::assertStringNotContainsString('action="refresh"', $stream);
    }

    #[TestDox('Le desk laisse épingler un duel, et le mur le suit')]
    public function testTheDeskPinsADuelAndTheWallFollowsIt(): void
    {
        $this->takesTheDesk();
        $round = $this->publishARound();
        $duel = $this->playedDuelOf($round);

        $this->client->request('GET', $this->url());
        $this->client->submitForm('Suivre ce duel', ['duel' => $duel->getId()->toRfc4122()]);

        self::assertResponseRedirects($this->url());

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/e/'.$this->code.'/master?t='.self::TOKEN);

        self::assertSelectorExists('#master-duel-'.$duel->getId()->toRfc4122());
    }

    #[TestDox("L'épingle survit au passage par une autre vue")]
    public function testThePinSurvivesADetourThroughAnotherView(): void
    {
        $this->takesTheDesk();
        $duel = $this->playedDuelOf($this->publishARound());

        $this->client->request('GET', $this->url());
        $this->client->submitForm('Suivre ce duel', ['duel' => $duel->getId()->toRfc4122()]);
        $this->chooses(MasterView::Ranking);

        // Projeter le classement trente secondes ne doit pas obliger le
        // commissaire à réépingler en revenant au duel.
        self::assertSame($duel->getId()->toRfc4122(), $this->event()->getMasterFocusDuelId()?->toRfc4122());
    }

    #[TestDox("« Le duel du moment » rend la main à la règle d'élection")]
    public function testTheDuelOfTheMomentGivesTheElectionRuleItsHandBack(): void
    {
        $this->takesTheDesk();
        $duel = $this->playedDuelOf($this->publishARound());

        $this->client->request('GET', $this->url());
        $this->client->submitForm('Suivre ce duel', ['duel' => $duel->getId()->toRfc4122()]);

        $this->client->request('GET', $this->url());
        $this->client->submitForm('Le duel du moment');

        self::assertNull($this->event()->getMasterFocusDuelId());
        self::assertSame(MasterView::Duel, $this->event()->getMasterView());
    }

    #[TestDox('Un formulaire sans jeton valide ne change pas le mur')]
    public function testAFormWithoutAValidTokenDoesNotChangeTheWall(): void
    {
        $this->takesTheDesk();

        $this->client->request('POST', $this->url(), [
            '_csrf_token' => 'au-hasard',
            'view' => MasterView::Ranking->value,
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(MasterView::Lobby, $this->event()->getMasterView());
    }

    private function chooses(MasterView $view): void
    {
        $this->client->request('GET', $this->url());
        $this->client->submitForm($view->label());
    }

    private function url(): string
    {
        return '/e/'.$this->code.'/desk/screen';
    }

    private function event(): Event
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        $event = self::getContainer()->get(EventRepository::class)->findOneBy(['joinCode' => $this->code]);
        self::assertInstanceOf(Event::class, $event);

        return $event;
    }

    private function playedDuelOf(Round $round): Duel
    {
        foreach ($round->getDuels() as $duel) {
            if (!$duel->isBye()) {
                return $duel;
            }
        }

        self::fail('Le tour n\'a pas de duel joué.');
    }

    private function publishARound(): Round
    {
        $event = $this->event();

        // La salle est au complet : le commissaire lance la partie, sans quoi
        // il n'y a ni tour ni marché (MVP-19b, #96).
        self::startTheGame($event);

        return self::getContainer()->get(PublishRound::class)(
            $event,
            self::getContainer()->get(GenerateRound::class)($event, self::nextGameId($event)),
        );
    }

    private function takesTheDesk(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/staff');
        $this->client->submitForm('Prendre le desk', ['password' => self::PASSWORD]);
        $this->client->followRedirect();
    }

    private function joins(string $nickname): void
    {
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'nickname' => $nickname,
            'avatar' => 'renard',
            'role' => 'player',
        ]);
        $this->client->followRedirect();
    }
}
