<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Domain\Exception\BetRefused;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\OutcomeDraft;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Entity\Outcome;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Service\OpenMarket;
use App\Module\Betting\Service\PlaceBet;
use App\Module\Betting\Service\Wallet;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Event\ParticipantJoined;
use App\Module\Core\Repository\EventRepository;
use App\Module\Duels\Domain\Exception\InvalidRound;
use App\Module\Duels\Domain\PairedDuel;
use App\Module\Duels\Domain\Pairing;
use App\Module\Duels\Domain\RoundPreview;
use App\Module\Duels\Event\RoundPublished;
use App\Module\Duels\Repository\RoundRepository;
use App\Module\Duels\Service\PublishRound;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Repository\TeamMatchRepository;
use App\Module\Teams\Service\GenerateTeamMatches;
use App\Tests\Support\SpyBus;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Ce que la partie refuse tant qu'elle n'est pas lancée
 * (MVP-19b, #96, doc/03-flow-partie.md §1, doc/06-paris-et-cotes.md §5).
 *
 * Le 26 septembre 2026, à trois joueurs, deux tours ont été publiés, un duel
 * réglé et quatre mises posées sur un évènement resté `open`. Rien ne l'a dit.
 * Cette classe rassemble les refus de ce moment-là, parce qu'ils partagent leur
 * mise en place — une partie qu'on ne lance pas — et que les autres classes
 * font l'inverse : `RoundTest`, `PlaceBetTest` et les desks lancent la partie,
 * une partie lancée ne se dé-lançant pas.
 *
 * Le marché de la mise y est ouvert **à la main**, par un appel direct à
 * `OpenMarket`. C'est délibéré : depuis #96 le chemin ordinaire — publier un
 * tour, annoncer un duel — ne sait plus produire cet état. La garde est la
 * dernière barrière avant un livre de comptes append-only, où une mise de trop
 * ne se retire pas ; elle se teste donc sur l'état qu'on redoute, pas seulement
 * sur celui qu'on sait encore atteindre.
 */
final class BeforeTheStartTest extends WebTestCase
{
    private const string PASSWORD = 'change-moi';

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

        foreach (['Alice', 'Bob'] as $nickname) {
            $this->joins($nickname);
            $this->client->getCookieJar()->clear();
        }

        // Le téléphone qui reste en main est celui du commissaire.
        $this->joins('David');
    }

    #[TestDox("Le desk des tours dit ce qui manque, et mène à l'endroit où le faire")]
    public function testTheRoundsDeskSaysWhatIsMissingAndLeadsToIt(): void
    {
        $this->takesTheDesk();

        $this->client->request('GET', '/e/'.$this->code.'/desk');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains(
            '.card__note',
            'La partie n\'est pas lancée : lance-la depuis la direction avant de générer un tour.',
        );
        self::assertSelectorNotExists('button:contains("Générer le tour 1")');

        // Le chemin de sortie, et pas la tuile « Direction » que le menu
        // porte de toute façon : c'est lui qui dit quoi faire. Un lien, et
        // non un bouton — il mène au geste, il ne le fait pas (#124).
        self::assertSelectorTextSame('main > a[href="/e/'.$this->code.'/desk/direction"]', 'Lancer la partie, dans Direction ›');
        self::assertSelectorNotExists('a.button[href="/e/'.$this->code.'/desk/direction"]');
    }

    #[TestDox("Générer un tour est refusé, même en s'adressant à la route directement")]
    public function testGeneratingARoundIsRefusedEvenStraightAtTheRoute(): void
    {
        $this->takesTheDesk();

        $this->client->request('POST', '/e/'.$this->code.'/desk/round', [
            '_csrf_token' => $this->csrf(),
            'game' => Uuid::v7()->toRfc4122(),
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'La partie n\'est pas lancée');
    }

    #[TestDox('Un aperçu resté en session ne se publie pas, et ne pose aucun duel')]
    public function testAPreviewLeftInTheSessionIsNotPublished(): void
    {
        $event = $this->event();

        // L'aperçu vit dans la session du desk entre le geste qui le compose et
        // celui qui le publie : rien n'empêchait qu'il y soit entré avant que
        // la partie ne soit lancée, et le republier poserait des duels et
        // ouvrirait leurs marchés.
        $preview = new RoundPreview(
            1,
            self::getContainer()->get(CatalogueReaderInterface::class)->forDuels($event)[0],
            new Pairing([new PairedDuel(
                $this->bettor($event, 'Alice')->getId()->toRfc4122(),
                $this->bettor($event, 'Bob')->getId()->toRfc4122(),
                1,
            )]),
            1,
            1,
        );

        try {
            self::getContainer()->get(PublishRound::class)($event, $preview);
            self::fail('Un tour s\'est publié sur une partie qui n\'est pas lancée.');
        } catch (InvalidRound $refusal) {
            self::assertSame(
                'La partie n\'est pas lancée : lance-la depuis la direction avant de publier un tour.',
                $refusal->getMessage(),
            );
        }

        self::assertSame([], self::getContainer()->get(RoundRepository::class)->of($event));
        self::assertSame([], SpyBus::of(RoundPublished::class));
    }

    #[TestDox("Le rattrapage des matchs d'équipe dit la même chose, avec son geste à lui")]
    public function testTheTeamMatchesFallbackSaysTheSameThing(): void
    {
        $this->takesTheDesk();

        $this->client->request('POST', '/e/'.$this->code.'/desk/teams/matches', ['_csrf_token' => $this->csrf()]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains(
            '.field__error',
            'La partie n\'est pas lancée : lance-la depuis la direction avant de poser les matchs d\'équipe.',
        );
    }

    #[TestDox("Le round robin ne se pose pas, même avec les équipes et les jeux qu'il faut")]
    public function testTheRoundRobinIsNotLaidDown(): void
    {
        $event = $this->event();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $entityManager->persist(new Team($event, $this->bettor($event, 'Alice'), 1));
        $entityManager->persist(new Team($event, $this->bettor($event, 'Bob'), 2));
        $entityManager->flush();

        self::assertSame([], self::getContainer()->get(GenerateTeamMatches::class)($event));
        self::assertSame([], self::getContainer()->get(TeamMatchRepository::class)->ofEvent($event));
    }

    #[TestDox('Une mise est refusée, et le livre de comptes ne bouge pas')]
    public function testAStakePlacedBeforeTheStartIsRefused(): void
    {
        $event = $this->event();

        self::assertSame(EventStatus::Open, $event->getStatus());

        $market = $this->openMarket($event);
        $chloe = $this->bettor($event, 'Chloé');
        $before = $this->balance($chloe);
        $written = $this->ledgerSize();

        try {
            self::getContainer()->get(PlaceBet::class)($chloe, $this->outcome($market, 'Alice'), 10);
            self::fail('Une mise est passée sur une partie qui n\'est pas lancée.');
        } catch (BetRefused $refusal) {
            self::assertSame('Les paris ouvriront avec la partie.', $refusal->getMessage());
        }

        self::assertSame($before, $this->balance($chloe));
        self::assertSame($written, $this->ledgerSize());
    }

    #[TestDox("Sur une partie finie, la mise est refusée en nommant l'état")]
    public function testAFinishedGameNamesItsStatus(): void
    {
        // Posé en SQL : `Event` n'a pas de `finish()`, et le desk n'a pas de
        // bouton « clore la partie ». L'état existe pourtant au schéma, donc
        // les gardes doivent le couvrir — c'est ce que fait déjà
        // `CatalogueGuardTest` pour le catalogue.
        $this->finishes();

        $event = $this->event();
        $market = $this->openMarket($event);
        $chloe = $this->bettor($event, 'Chloé');

        try {
            self::getContainer()->get(PlaceBet::class)($chloe, $this->outcome($market, 'Alice'), 10);
            self::fail('Une mise est passée sur une partie finie.');
        } catch (BetRefused $refusal) {
            self::assertSame('La partie est terminée : on ne mise plus.', $refusal->getMessage());
        }

        // Le desk, lui, n'a rien à dire d'une partie finie : elle sort de
        // `EventFinder::joinable()`, donc toutes ses pages répondent comme un
        // code inconnu. La phrase que `Launch::obstacle()` lui réserve se
        // vérifie en unitaire, dans `LaunchTest`.
    }

    /** L'évènement passe `finished`, par le seul chemin qui existe : la base. */
    private function finishes(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->getConnection()->executeStatement(
            'UPDATE core_event SET status = :status WHERE join_code = :code',
            ['status' => EventStatus::Finished->value, 'code' => $this->code],
        );
        $entityManager->clear();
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

    /** Le jeton du desk, lu sur une page qui en porte un formulaire. */
    private function csrf(): string
    {
        $this->client->request('GET', '/e/'.$this->code.'/desk/direction');

        return (string) $this->client->getCrawler()->filter('input[name="_csrf_token"]')->first()->attr('value');
    }

    /** Le noyau redémarre entre deux requêtes : l'évènement se relit à chaque fois. */
    private function event(): Event
    {
        $event = self::getContainer()->get(EventRepository::class)->findOneByJoinCode(JoinCode::fromString($this->code));

        self::assertInstanceOf(Event::class, $event);

        return $event;
    }

    private function openMarket(Event $event): Market
    {
        return self::getContainer()->get(OpenMarket::class)(
            $event,
            SubjectType::Duel,
            Uuid::v7(),
            MarketKind::Winner,
            [
                OutcomeDraft::player('Alice', $this->bettor($event, 'Alice')->getId()),
                OutcomeDraft::player('Bob', $this->bettor($event, 'Bob')->getId()),
            ],
        );
    }

    private function outcome(Market $market, string $label): Outcome
    {
        foreach ($market->getOutcomes() as $outcome) {
            if ($label === $outcome->getLabel()) {
                return $outcome;
            }
        }

        self::fail(\sprintf('Le marché n\'a pas de camp « %s ».', $label));
    }

    private function balance(Participant $participant): int
    {
        return self::getContainer()->get(Wallet::class)->balance($participant);
    }

    private function ledgerSize(): int
    {
        return \count(self::getContainer()->get(EntityManagerInterface::class)->getRepository(LedgerEntry::class)->findAll());
    }

    /** Un parieur déjà entré, ou un nouveau venu avec sa cagnotte de départ. */
    private function bettor(Event $event, string $nickname): Participant
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $name = Nickname::fromString($nickname);
        $participant = $entityManager->getRepository(Participant::class)->findOneBy(['nicknameKey' => $name->key]);

        if ($participant instanceof Participant) {
            return $participant;
        }

        $participant = new Participant($event, $name, 'renard', ParticipantRole::Player);
        $entityManager->persist($participant);
        $entityManager->flush();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(
            new ParticipantJoined($participant->getId(), $event->getId(), $participant->getRole()),
        );

        return $participant;
    }
}
