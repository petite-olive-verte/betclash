<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\MasterView;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Duels\Service\GenerateRound;
use App\Module\Duels\Service\PublishRound;
use App\Module\Duels\Service\RecordLeg;
use App\Shared\Realtime\Topic;
use App\Tests\Support\ChoosesTheGameOfTheRound;
use App\Tests\Support\SpyHub;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * La remise des prix, du desk au mur (MVP-24, doc/14-design-brief.md §6.5).
 *
 * On observe ce que la salle voit — la page du mur — et ce qui part vers elle
 * par Mercure, plutôt que l'état des titres en base.
 */
final class DeskCeremonyTest extends WebTestCase
{
    use ChoosesTheGameOfTheRound;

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

        // Le dernier garde sa session : c'est ce téléphone-là qui prendra le
        // desk, et le desk n'est ouvert qu'à un participant.
        $this->joins('David');
    }

    #[TestDox("L'onglet Cérémonie annonce le titre qui vient, avant toute révélation")]
    public function testTheCeremonyTabAnnouncesTheTitleToCome(): void
    {
        $this->opensTheCeremony();
        $this->takesTheDesk();

        $this->client->request('GET', $this->deskUrl());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.desk-ceremony__next', 'Champion des duels');
    }

    #[TestDox('Le mur montre le titre révélé, et pas les suivants')]
    public function testTheWallShowsTheRevealedTitleAndNotTheNextOnes(): void
    {
        $this->opensTheCeremony();
        $this->takesTheDesk();
        $this->projects();
        $this->reveals(1);

        $this->client->request('GET', $this->masterUrl());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.master-ceremony__title', 'Champion des duels');
        self::assertSelectorTextContains('.master-ceremony__next', 'Équipe championne');
        self::assertSelectorNotExists('.master-ceremony__standing[data-title="team_champion"]');
    }

    #[TestDox('Un second appui sur la même position ne brûle pas le titre suivant')]
    public function testASecondPressOnTheSamePositionDoesNotBurnTheNextTitle(): void
    {
        $this->opensTheCeremony();
        $this->takesTheDesk();
        $this->projects();
        $this->reveals(1);
        $this->reveals(1);

        $this->client->request('GET', $this->masterUrl());

        self::assertSelectorTextContains('.master-ceremony__next', 'Équipe championne');
    }

    #[TestDox("Une position qui n'est pas celle qui vient ne décerne rien")]
    public function testAPositionThatIsNotTheNextOneAwardsNothing(): void
    {
        $this->opensTheCeremony();
        $this->takesTheDesk();
        $this->projects();

        // Le champion absolu ferme la cérémonie. Poster sa position d'emblée
        // ne doit pas le décerner avant les quatre autres : le desk dit quel
        // titre il croyait suivant, il ne choisit pas dans le programme.
        $this->reveals(5);

        $this->client->request('GET', $this->masterUrl());

        self::assertSelectorTextContains('.master-ceremony__next', 'Champion des duels');
        self::assertSelectorNotExists('.master-ceremony__title');
    }

    #[TestDox('Un titre que personne n\'a mérité se révèle « non décerné »')]
    public function testATitleNobodyEarnedRevealsAsNotAwarded(): void
    {
        $this->opensTheCeremony();
        $this->takesTheDesk();
        $this->projects();

        foreach ([1, 2, 3, 4] as $position) {
            $this->reveals($position);
        }

        $this->client->request('GET', $this->masterUrl());

        self::assertSelectorTextContains('.master-ceremony__title', 'Meilleur créateur');
        self::assertSelectorTextContains('.master-ceremony__empty', 'Non décerné');
    }

    #[TestDox('Quand tout est révélé, le desk ne propose plus de révéler')]
    public function testWhenEverythingIsRevealedTheDeskOffersNoMoreReveal(): void
    {
        $this->opensTheCeremony();
        $this->takesTheDesk();

        foreach ([1, 2, 3, 4, 5] as $position) {
            $this->reveals($position);
        }

        $this->client->request('GET', $this->deskUrl());

        self::assertSelectorNotExists('.desk-ceremony__reveal');
        self::assertSelectorTextContains('.desk-ceremony__done', 'Tous les titres');
    }

    #[TestDox('Une révélation sans jeton CSRF est refusée')]
    public function testARevealWithoutACsrfTokenIsRefused(): void
    {
        $this->opensTheCeremony();
        $this->takesTheDesk();

        $this->client->request('POST', $this->deskUrl().'/reveal', ['position' => 1]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    #[TestDox('Une révélation repousse la vue entière du mur sur le canal `state`')]
    public function testARevealPushesTheWholeWallViewOnTheStateChannel(): void
    {
        $this->opensTheCeremony();
        $this->takesTheDesk();
        $this->projects();

        SpyHub::forget();
        $this->reveals(1);

        $published = SpyHub::on(Topic::state($this->event()->getId()));

        self::assertCount(1, $published);
        self::assertStringContainsString('<turbo-stream action="replace" target="master-view">', $published[0]->getData());
        self::assertStringContainsString('Champion des duels', $published[0]->getData());
        self::assertStringNotContainsString('action="refresh"', $published[0]->getData());
    }

    #[TestDox("Un joueur sans le mot de passe n'atteint pas l'onglet Cérémonie")]
    public function testAPlayerWithoutThePasswordDoesNotReachTheCeremonyTab(): void
    {
        $this->opensTheCeremony();

        $this->client->request('GET', $this->deskUrl());

        self::assertResponseRedirects('/e/'.$this->code.'/staff');
    }

    #[TestDox('Les titres déjà décernés restent au mur quand le suivant se révèle')]
    public function testAlreadyAwardedTitlesStayOnTheWallWhenTheNextIsRevealed(): void
    {
        $this->opensTheCeremony();
        $this->takesTheDesk();
        $this->projects();
        $this->reveals(1);
        $this->reveals(2);

        $this->client->request('GET', $this->masterUrl());

        // Le titre en cours est le deuxième, et le premier reste lisible : la
        // salle doit se souvenir de qui a eu quoi.
        self::assertSelectorTextContains('.master-ceremony__title', 'Équipe championne');
        self::assertSelectorTextContains('.master-ceremony__done', 'Champion des duels');
    }

    #[TestDox('Le desk dit combien de titres restent à révéler')]
    public function testTheDeskSaysHowManyTitlesAreLeftToReveal(): void
    {
        $this->opensTheCeremony();
        $this->takesTheDesk();
        $this->reveals(1);

        $this->client->request('GET', $this->deskUrl());

        self::assertSelectorTextContains('.desk-ceremony__left', '4');
    }

    private function reveals(int $position): void
    {
        $this->client->request('GET', $this->deskUrl());
        $this->client->submitForm('Révéler le titre suivant', ['position' => $position]);
        $this->client->followRedirect();
    }

    private function projects(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/desk/screen');
        $this->client->submitForm(MasterView::Ceremony->label());
        $this->client->followRedirect();
    }

    private function deskUrl(): string
    {
        return '/e/'.$this->code.'/desk/ceremony';
    }

    private function masterUrl(): string
    {
        return '/e/'.$this->code.'/master?t='.self::TOKEN;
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

    private function takesTheDesk(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/staff');
        $this->client->submitForm('Prendre le desk', ['password' => self::PASSWORD]);
        $this->client->followRedirect();
    }

    private function opensTheCeremony(): void
    {
        $changePhase = self::getContainer()->get(ChangePhase::class);
        $event = $this->event();

        $changePhase->start($event);
        $this->playsARound();

        $event = $this->event();

        while (PhaseKind::Ceremony !== $event->getActivePhase()?->getKind()) {
            $changePhase->next($event);
        }
    }

    private function playsARound(): void
    {
        $event = $this->event();
        $round = self::getContainer()->get(PublishRound::class)(
            $event,
            self::getContainer()->get(GenerateRound::class)($event, self::nextGameId($event)),
        );

        $recordLeg = self::getContainer()->get(RecordLeg::class);

        foreach ($round->getDuels() as $duel) {
            while (!$duel->isDecided()) {
                $recordLeg($duel, $duel->getParticipantA(), null);
            }
        }
    }

    private function event(): Event
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        $event = self::getContainer()->get(EventRepository::class)->findOneBy([]);

        self::assertInstanceOf(Event::class, $event);

        return $event;
    }
}
