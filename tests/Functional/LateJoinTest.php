<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Contract\BalanceReaderInterface;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\WithdrawParticipant;
use App\Module\Duels\Domain\Exception\InvalidRound;
use App\Module\Duels\Domain\Pairing;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Service\GenerateRound;
use App\Module\Duels\Service\PublishRound;
use App\Shared\Realtime\Topic;
use App\Tests\Support\Avatars;
use App\Tests\Support\SpyHub;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Le retardataire qui veut jouer (#264) : la partie est lancée, il entre en
 * choisissant « Je joue », et le greffier valide son entrée. Il joue alors les
 * duels des tours qui suivent ; le tour déjà publié ne bouge pas.
 *
 * Avant, il entrait dans le public sans qu'on le lui dise, et personne au desk
 * ne pouvait le faire jouer.
 */
final class LateJoinTest extends WebTestCase
{
    private const string PASSWORD = 'change-moi';

    private KernelBrowser $desk;

    private string $code;

    protected function setUp(): void
    {
        $this->desk = self::createClient();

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
            $this->desk->getCookieJar()->clear();
        }

        $this->joins('Olive');
        $this->desk->request('GET', '/e/'.$this->code.'/staff');
        $this->desk->submitForm('Entrer comme commissaire', ['password' => self::PASSWORD]);

        $this->desk->request('GET', $this->direction());
        $this->desk->clickLink('Lancer la partie');
        $this->desk->submitForm('Confirmer le lancement');

        SpyHub::forget();
    }

    #[TestDox('Partie lancée, l\'entrée prévient que le greffier valide qui veut jouer')]
    public function testOnceRunningTheJoinFormSaysTheScorekeeperValidatesPlayers(): void
    {
        $this->desk->getCookieJar()->clear();
        $this->desk->request('GET', '/j/'.$this->code);

        self::assertSelectorTextContains('.join-late', 'La partie a commencé');
        self::assertSelectorTextContains('.join-late', 'le greffier valide');
    }

    #[TestDox('Partie lancée, « Je joue » entre dans le public avec une demande pour jouer')]
    public function testOnceRunningIWantToPlayEntersTheAudienceWithARequest(): void
    {
        $phone = $this->latecomer('Zoé');

        $zoe = $this->participant('Zoé');
        self::assertSame(ParticipantRole::Spectator, $zoe->getRole());
        self::assertTrue($zoe->wantsToPlay());

        // Son téléphone le lui dit : on attend le greffier, et on parie en attendant.
        $this->onPhone($phone, function (): void {
            $this->desk->request('GET', '/e/'.$this->code);
            self::assertSelectorTextContains('#play-request', 'Demande envoyée');
            self::assertSelectorTextContains('.identity__role', 'Public');
        });
    }

    #[TestDox('Partie lancée, « Je regarde » reste un choix, sans demande')]
    public function testOnceRunningWatchingStaysAChoiceWithoutARequest(): void
    {
        $phone = $this->latecomer('Zoé', 'spectator');

        $zoe = $this->participant('Zoé');
        self::assertSame(ParticipantRole::Spectator, $zoe->getRole());
        self::assertFalse($zoe->wantsToPlay());

        // Mais son téléphone lui laisse demander plus tard.
        $this->onPhone($phone, function (): void {
            $this->desk->request('GET', '/e/'.$this->code);
            self::assertSelectorExists('#play-request button:contains("Je veux jouer")');
        });
    }

    #[TestDox('Un spectateur demande à jouer depuis son téléphone')]
    public function testASpectatorAsksToPlayFromTheirPhone(): void
    {
        $phone = $this->latecomer('Zoé', 'spectator');

        $this->onPhone($phone, function (): void {
            $this->desk->request('GET', '/e/'.$this->code);
            $this->desk->submitForm('Je veux jouer');
        });

        self::assertResponseRedirects('/e/'.$this->code);
        self::assertTrue($this->participant('Zoé')->wantsToPlay());
    }

    #[TestDox('La barre du desk signale la demande sur chaque section, et la Direction la montre')]
    public function testTheDeskBarFlagsTheRequestAndTheDirectionShowsIt(): void
    {
        $this->latecomer('Zoé');

        $this->desk->request('GET', '/e/'.$this->code.'/desk');
        self::assertSelectorTextContains('.desk-next--request', 'Zoé veut jouer');

        $this->desk->request('GET', $this->direction());
        self::assertSelectorTextContains('#demandes', 'Zoé');
        self::assertSelectorExists('#demandes a:contains("Faire jouer")');
        self::assertSelectorExists('#demandes a:contains("Refuser")');
    }

    #[TestDox('Valider fait jouer le retardataire au tour suivant, sans toucher au tour publié')]
    public function testAdmittingMakesTheLatecomerPlayTheNextRoundNotThePublishedOne(): void
    {
        $published = $this->publishARound();
        $this->latecomer('Zoé');
        $zoe = $this->participant('Zoé')->getId();

        $this->desk->request('GET', $this->direction());
        $this->desk->clickLink('Faire jouer Zoé');

        // L'écran dit ce que la validation engage, avant d'écrire.
        self::assertSelectorTextContains('.engage', 'prochain tour');
        self::assertSelectorTextContains('.engage', 'déjà publié');
        $this->desk->submitForm('Confirmer son entrée');

        self::assertResponseRedirects($this->direction());
        $admitted = $this->participant('Zoé');
        self::assertSame(ParticipantRole::Player, $admitted->getRole());
        self::assertFalse($admitted->wantsToPlay());

        // Son téléphone l'apprend tout de suite, sur son canal privé.
        $pushed = SpyHub::on(Topic::participant($admitted->getEvent()->getId(), $zoe));
        self::assertCount(1, $pushed);
        self::assertStringContainsString('Tu joues', $pushed[0]->getData());

        // Le tour publié n'a pas bougé : quatre joueurs, deux duels.
        self::assertCount(2, $this->reloadRound($published)->getDuels());

        // Le suivant l'apparie avec les autres.
        $next = self::getContainer()->get(GenerateRound::class)($this->event());
        self::assertContains($zoe->toRfc4122(), $this->paired($next->pairing));

        // Et la barre du desk n'a plus rien à signaler.
        $this->desk->request('GET', '/e/'.$this->code.'/desk');
        self::assertSelectorNotExists('.desk-next--request');
    }

    #[TestDox('Refuser laisse le retardataire dans le public, et le lui dit')]
    public function testDecliningLeavesTheLatecomerInTheAudience(): void
    {
        $this->latecomer('Zoé');

        $this->desk->request('GET', $this->direction());
        $this->desk->clickLink('Refuser Zoé');
        $this->desk->submitForm('Confirmer le refus');

        self::assertResponseRedirects($this->direction());
        $zoe = $this->participant('Zoé');
        self::assertSame(ParticipantRole::Spectator, $zoe->getRole());
        self::assertFalse($zoe->wantsToPlay());

        $pushed = SpyHub::on(Topic::participant($zoe->getEvent()->getId(), $zoe->getId()));
        self::assertCount(1, $pushed);
        self::assertStringContainsString('pas validé', $pushed[0]->getData());
    }

    #[TestDox('Le commissaire peut faire jouer un spectateur qui n\'a rien demandé')]
    public function testTheCommissionerCanAdmitASpectatorWhoDidNotAsk(): void
    {
        $this->latecomer('Zoé', 'spectator');

        $this->desk->request('GET', $this->direction());
        $this->desk->clickLink('Faire jouer Zoé');
        $this->desk->submitForm('Confirmer son entrée');

        self::assertSame(ParticipantRole::Player, $this->participant('Zoé')->getRole());
    }

    #[TestDox('Un joueur, ou un forfait, ne se fait pas « faire jouer »')]
    public function testAPlayerOrAForfeitCannotBeAdmitted(): void
    {
        $alice = $this->participant('Alice')->getId()->toRfc4122();

        $this->desk->request('GET', $this->direction());
        self::assertSelectorNotExists('a:contains("Faire jouer Alice")');

        // Un lien forgé ramène à la Direction, sans écran qui mentirait.
        $this->desk->request('GET', $this->direction().'/engage/admit?participant='.$alice);
        self::assertResponseRedirects($this->direction());

        // Un envoi forgé est refusé, et Alice reste comme elle était.
        $this->desk->request('GET', $this->direction().'/engage/next');
        $token = $this->desk->getCrawler()->filter('input[name="_csrf_token"]')->first()->attr('value');
        $this->desk->request('POST', $this->direction().'/admit', ['_csrf_token' => $token, 'participant' => $alice, 'engage' => 'admit']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(ParticipantRole::Player, $this->participant('Alice')->getRole());
    }

    #[TestDox('Un spectateur forfait ne se fait pas « faire jouer », et sa demande tombe')]
    public function testAWithdrawnSpectatorCannotBeAdmittedAndTheirRequestFalls(): void
    {
        $this->latecomer('Zoé');
        $zoe = $this->participant('Zoé');
        self::getContainer()->get(WithdrawParticipant::class)($zoe);

        self::assertFalse($this->participant('Zoé')->wantsToPlay());

        $this->desk->request('GET', $this->direction().'/engage/admit?participant='.$zoe->getId()->toRfc4122());
        self::assertResponseRedirects($this->direction());

        $this->desk->request('GET', $this->direction());
        self::assertSelectorNotExists('a:contains("Faire jouer Zoé")');
    }

    #[TestDox('La demande se voit aussi depuis les autres sections du desk')]
    public function testTheRequestShowsFromOtherDeskSections(): void
    {
        $this->latecomer('Zoé');

        $this->desk->request('GET', '/e/'.$this->code.'/desk/screen');

        self::assertSelectorTextContains('.desk-next--request', 'Zoé veut jouer');
    }

    #[TestDox('Faire jouer garde les jetons du retardataire')]
    public function testAdmittingKeepsTheLatecomersTokens(): void
    {
        $this->latecomer('Zoé');
        $before = self::getContainer()->get(BalanceReaderInterface::class)->balance($this->participant('Zoé'));
        self::assertGreaterThan(0, $before);

        $this->desk->request('GET', $this->direction());
        $this->desk->clickLink('Faire jouer Zoé');
        $this->desk->submitForm('Confirmer son entrée');

        self::assertSame($before, self::getContainer()->get(BalanceReaderInterface::class)->balance($this->participant('Zoé')));
    }

    #[TestDox('Un aperçu composé avant la validation ne se publie pas : il oublierait le retardataire')]
    public function testAPreviewComposedBeforeTheAdmissionIsNotPublished(): void
    {
        $preview = self::getContainer()->get(GenerateRound::class)($this->event());

        $this->latecomer('Zoé');
        $this->desk->request('GET', $this->direction());
        $this->desk->clickLink('Faire jouer Zoé');
        $this->desk->submitForm('Confirmer son entrée');

        try {
            self::getContainer()->get(PublishRound::class)($this->event(), $preview);
            self::fail('Le tour a été publié sans Zoé.');
        } catch (InvalidRound $refusal) {
            self::assertStringContainsString('Zoé', $refusal->getMessage());
            self::assertStringContainsString('Régénère', $refusal->getMessage());
        }

        // Régénéré, il la compte.
        $round = $this->publishARound();
        self::assertCount(3, $this->reloadRound($round)->getDuels());
    }

    #[TestDox('Au desk, l\'aperçu refusé laisse la place à « Générer » : le greffier n\'est pas coincé')]
    public function testAtTheDeskARefusedPreviewMakesWayForGenerate(): void
    {
        $this->publishARound();
        $this->latecomer('Zoé');

        $this->desk->request('GET', '/e/'.$this->code.'/desk');
        $this->desk->submitForm('Générer le tour 2');

        $this->desk->request('GET', $this->direction());
        $this->desk->clickLink('Faire jouer Zoé');
        $this->desk->submitForm('Confirmer son entrée');

        $this->desk->request('GET', '/e/'.$this->code.'/desk/round/preview');
        $this->desk->submitForm('Publier le tour 2');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('body', 'Zoé a rejoint la partie depuis l\'aperçu');
        self::assertSelectorExists('button:contains("Générer le tour 2")');

        $this->desk->submitForm('Générer le tour 2');
        $this->desk->followRedirect();
        $this->desk->submitForm('Publier le tour 2');
        self::assertResponseRedirects('/e/'.$this->code.'/desk');
    }

    #[TestDox('Une relance garde la demande en attente')]
    public function testARestartKeepsThePendingRequest(): void
    {
        $this->latecomer('Zoé');

        $this->desk->request('GET', $this->direction());
        $this->desk->clickLink('Relancer la partie');
        $this->desk->submitForm('Confirmer la relance', ['code' => $this->code]);

        $zoe = $this->participant('Zoé');
        self::assertSame(ParticipantRole::Spectator, $zoe->getRole());
        self::assertTrue($zoe->wantsToPlay());
    }

    #[TestDox('Avant le lancement, « Je joue » fait toujours un joueur, sans validation')]
    public function testBeforeTheLaunchIWantToPlayStillMakesAPlayer(): void
    {
        // La partie de ce test est lancée : on en vérifie l'avant sur une
        // relance, qui revient ouverte avec les mêmes joueurs.
        $this->desk->request('GET', $this->direction());
        $this->desk->clickLink('Relancer la partie');
        $this->desk->submitForm('Confirmer la relance', ['code' => $this->code]);

        $this->latecomer('Zoé');

        $zoe = $this->participant('Zoé');
        self::assertSame(ParticipantRole::Player, $zoe->getRole());
        self::assertFalse($zoe->wantsToPlay());
    }

    /**
     * Un retardataire, sur son propre téléphone : le client sert aux deux, et
     * ce sont les cookies qu'on échange. Rend ceux du téléphone.
     *
     * @return array<Cookie>
     */
    private function latecomer(string $nickname, string $role = 'player'): array
    {
        $desk = $this->desk->getCookieJar()->all();
        $this->desk->getCookieJar()->clear();

        $this->joins($nickname, $role);
        $phone = $this->desk->getCookieJar()->all();

        $this->wears($desk);

        return $phone;
    }

    /**
     * Ce que le téléphone fait, puis le desk reprend la main.
     *
     * @param array<Cookie> $phone
     */
    private function onPhone(array $phone, callable $gesture): void
    {
        $desk = $this->desk->getCookieJar()->all();
        $this->wears($phone);

        $gesture();

        $this->wears($desk);
    }

    /** @param array<Cookie> $cookies */
    private function wears(array $cookies): void
    {
        $this->desk->getCookieJar()->clear();

        foreach ($cookies as $cookie) {
            $this->desk->getCookieJar()->set($cookie);
        }
    }

    private function joins(string $nickname, string $role = 'player'): void
    {
        $this->desk->request('GET', '/j/'.$this->code);
        $this->desk->submitForm('Entrer dans la partie', [
            'nickname' => $nickname,
            'avatar' => Avatars::next(),
            'role' => $role,
        ]);
        $this->desk->followRedirect();
    }

    private function direction(): string
    {
        return '/e/'.$this->code.'/desk/direction';
    }

    private function event(): Event
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $event = self::getContainer()->get(EventRepository::class)->findOneBy(['joinCode' => $this->code]);
        self::assertInstanceOf(Event::class, $event);

        return $event;
    }

    private function participant(string $nickname): Participant
    {
        $event = $this->event();

        $participant = self::getContainer()->get(ParticipantRepository::class)->findOneBy(['event' => $event, 'nickname' => $nickname]);
        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }

    private function publishARound(): Round
    {
        $event = $this->event();

        return self::getContainer()->get(PublishRound::class)(
            $event,
            self::getContainer()->get(GenerateRound::class)($event),
        );
    }

    private function reloadRound(Round $round): Round
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $reloaded = self::getContainer()->get(EntityManagerInterface::class)->find(Round::class, $round->getId());
        self::assertInstanceOf(Round::class, $reloaded);

        return $reloaded;
    }

    /**
     * Tous les joueurs qu'un appariement fait jouer.
     *
     * @return list<string>
     */
    private function paired(Pairing $pairing): array
    {
        $ids = [];

        foreach ($pairing->duels as $duel) {
            $ids[] = $duel->a;

            if (null !== $duel->b) {
                $ids[] = $duel->b;
            }
        }

        return $ids;
    }
}
