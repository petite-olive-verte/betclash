<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Domain\BetStatus;
use App\Module\Betting\Domain\Exception\BetRefused;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\MarketStatus;
use App\Module\Betting\Domain\OutcomeDraft;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\Bet;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Entity\Outcome;
use App\Module\Betting\Event\MarketClosed;
use App\Module\Betting\Event\MarketSettled;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\BetRepository;
use App\Module\Betting\Service\CloseMarket;
use App\Module\Betting\Service\OpenMarket;
use App\Module\Betting\Service\PlaceBet;
use App\Module\Betting\Service\SettleMarket;
use App\Module\Betting\Service\Wallet;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Event\ParticipantJoined;
use App\Tests\Support\SpyBus;
use App\Tests\Support\StartsTheGame;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * La course entre la pose d'une mise et la fermeture du guichet
 * (doc/06-paris-et-cotes.md §5, #130).
 *
 * La salle mise jusqu'à la dernière seconde, et le greffier saisit la manche 1
 * au même moment. Ce qui tient cette course, ce n'est pas la comparaison de
 * deux horodatages — ils sont posés par PHP avant le `COMMIT`, et écrits à la
 * seconde — c'est un **verrou** sur la ligne du marché : partagé à la pose,
 * exclusif à la fermeture.
 *
 * Un verrou ne s'observe pas sur une seule connexion. Chaque test qui en
 * regarde un ouvre donc une **seconde** connexion Postgres, lui fait tenir la
 * ligne du marché, et borne l'attente de la première par un `lock_timeout` :
 * l'attente devient une exception, donc une assertion.
 */
final class ClosingRaceTest extends KernelTestCase
{
    use StartsTheGame;

    /**
     * Le garde-fou de la suite : aucune requête n'attend un verrou plus
     * longtemps que ça, donc un verrou resté pendu échoue au lieu de bloquer
     * la CI. Large, parce qu'il vaut pour les tests qui n'attendent rien.
     */
    private const string LOCK_BUDGET = '5s';

    /**
     * Le budget des deux tests qui **veulent** une attente : la connexion
     * rivale tient sa ligne pour toute la durée du test, il n'y a rien à
     * attendre au-delà.
     */
    private const string SHORT_LOCK_BUDGET = '250ms';

    private Event $event;

    // Trois parieurs, d'aucun camp — et au moins deux, sans quoi la partie ne
    // se lance pas.
    private Participant $chloe;

    private Participant $diane;

    private Participant $emile;

    /** La seconde connexion, celle qui tient la ligne du marché. */
    private ?Connection $rival = null;

    protected function setUp(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        // Le budget d'attente est posé **avant** la reconstruction du schéma :
        // une connexion rivale restée ouverte sur un test en échec ferait
        // pendre le `DROP TABLE` du test suivant, indéfiniment, en CI.
        $entityManager->getConnection()->executeStatement(\sprintf("SET lock_timeout = '%s'", self::LOCK_BUDGET));

        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        foreach (LedgerGuard::install() as $sql) {
            $entityManager->getConnection()->executeStatement($sql);
        }

        $this->event = self::getContainer()->get(OlympiadeFixtures::class)->load();
        $this->chloe = $this->bettor('Chloé');
        $this->diane = $this->bettor('Diane');
        $this->emile = $this->bettor('Émile');

        self::startTheGame($this->event);

        SpyBus::forget();
    }

    protected function tearDown(): void
    {
        if ($this->rival instanceof Connection) {
            if ($this->rival->isTransactionActive()) {
                $this->rival->rollBack();
            }

            $this->rival->close();
            $this->rival = null;
        }

        parent::tearDown();
    }

    #[TestDox('La fermeture en cours refuse la pose, sans débiter personne')]
    public function testAClosingInProgressRefusesTheStakeWithoutDebitingAnyone(): void
    {
        $market = $this->open();

        // `FOR NO KEY UPDATE`, et non `FOR UPDATE` : c'est exactement le
        // verrou qu'un `UPDATE bet_market SET status` prend, donc la fermeture
        // la plus faible qu'on puisse avoir en vol. L'insertion de la mise
        // prend déjà, par sa clé étrangère, un `FOR KEY SHARE` sur la ligne du
        // marché — mais il est compatible avec celui-là, et ne retient rien.
        // Ce qui retient la pose ici est son propre verrou partagé, ou rien.
        $ledger = $this->ledgerKinds($this->connection());

        $rival = $this->holdMarketRow($market, 'FOR NO KEY UPDATE');

        try {
            self::getContainer()->get(PlaceBet::class)($this->chloe, $this->outcome($market, 'Alice'), 10);
            self::fail('La pose aurait dû attendre le verrou de la fermeture, et renoncer.');
        } catch (DriverException) {
        }

        // La transaction de la pose a été défaite, donc l'`EntityManager` est
        // fermé : ce qui reste de la mise se lit sur la connexion rivale. Le
        // livre est regardé en entier, et pas à la seule nature `bet_stake` :
        // une pose défaite ne doit y avoir rien ajouté du tout.
        self::assertSame([], $rival->fetchAllAssociative('SELECT id FROM bet_bet'));
        self::assertSame($ledger, $this->ledgerKinds($rival));
    }

    #[TestDox('Le parieur réveillé par la fermeture est refusé, pas débité')]
    public function testTheBettorWokenByTheClosingIsRefusedRatherThanDebited(): void
    {
        $market = $this->open();

        // Le chemin réel, celui qui n'a pas de `lock_timeout` en production :
        // la fermeture a pris le verrou la première et a committé, le parieur
        // a attendu derrière, et il se réveille. Notre entité, elle, croit
        // encore le guichet ouvert — c'est exactement le bug du ticket.
        $this->closeRowBehindOurBack($market);

        $ledger = $this->ledgerKinds($this->connection());

        try {
            self::getContainer()->get(PlaceBet::class)($this->chloe, $this->outcome($market, 'Alice'), 10);
            self::fail('Le parieur aurait dû relire le guichet fermé sous son verrou, et être refusé.');
        } catch (BetRefused $refused) {
            self::assertSame('Le guichet est fermé : le duel a commencé.', $refused->getMessage());
        }

        self::assertSame([], $this->connection()->fetchAllAssociative('SELECT id FROM bet_bet'));
        self::assertSame($ledger, $this->ledgerKinds($this->connection()));
    }

    #[TestDox("Une pose en cours retarde la fermeture, elle ne l'ampute pas")]
    public function testAStakeInProgressDelaysTheClosingRatherThanCuttingIt(): void
    {
        $market = $this->open();

        // Le verrou partagé qu'une pose tient sur la ligne du marché pendant
        // toute sa transaction : la fermeture doit attendre derrière.
        $this->holdMarketRow($market, 'FOR SHARE');

        try {
            self::getContainer()->get(CloseMarket::class)($market);
            self::fail('La fermeture aurait dû attendre la pose en cours, et renoncer.');
        } catch (DriverException) {
        }

        self::assertSame([], SpyBus::of(MarketClosed::class));
        self::assertSame([['status' => 'open']], $this->marketStatus($market));
    }

    #[TestDox("Une fermeture concurrente ne ferme pas deux fois, et n'explose pas")]
    public function testAConcurrentClosingDoesNotCloseTwiceNorBlowUp(): void
    {
        $market = $this->open();

        // L'autre fermeur a committé : le coup d'envoi, le verdict qui ferme
        // s'il trouve le guichet ouvert, la fermeture manuelle du commissaire
        // — ils existent tous les trois. Notre entité, elle, croit encore le
        // marché ouvert.
        $this->closeRowBehindOurBack($market);

        self::getContainer()->get(CloseMarket::class)($market);

        self::assertSame(MarketStatus::Closed, $market->getStatus());
        self::assertSame([], SpyBus::of(MarketClosed::class));
    }

    #[TestDox('Une mise arrivée après la fermeture est rendue, et ne pèse pas dans la cagnotte')]
    public function testABetThatLandedAfterTheClosingIsGivenBackAndDoesNotWeighInThePool(): void
    {
        $market = $this->open();
        $alice = $this->outcome($market, 'Alice');
        $bob = $this->outcome($market, 'Bob');

        $this->bet($this->chloe, $alice, 20);
        $this->bet($this->diane, $bob, 20);
        $late = $this->bet($this->emile, $bob, 20);

        self::getContainer()->get(CloseMarket::class)($market);

        // Aucun chemin de code ne produit plus cette mise-là : le verrou de la
        // pose l'interdit. On fabrique donc l'état que le filet doit rattraper.
        $this->postDate($late);

        self::getContainer()->get(SettleMarket::class)($market, $bob);

        // La cagnotte est celle des mises admises, amorce comprise : 20 + 5 sur
        // chaque camp, donc 50. Diane touche ceil(20 × 50 / 25) = 40. Si la
        // tardive avait compté, elle aurait payé 20 × 70 / 45 = 32, et sa mise
        // aurait déplacé la cote de toute la salle.
        self::assertSame(BetStatus::Won, $this->betOf($market, $this->diane)->getStatus());
        self::assertSame(40, $this->betOf($market, $this->diane)->getPayout());
        self::assertSame(100 - 20 + 40, $this->balance($this->diane));
        self::assertSame(40, SpyBus::of(MarketSettled::class)[0]->totalPaid);

        // La tardive est rendue, entière, et son parieur retrouve son solde.
        self::assertSame(BetStatus::Refunded, $late->getStatus());
        self::assertNull($late->getPayout());
        self::assertSame(100, $this->balance($this->emile));

        $refunds = $this->entityManager()->getRepository(LedgerEntry::class)->findBy(['kind' => LedgerKind::BetRefund]);

        self::assertCount(1, $refunds);
        self::assertSame(20, $refunds[0]->getAmount());

        // Le perdant reste perdant : on ne rend pas la mise de Chloé.
        self::assertSame(100 - 20, $this->balance($this->chloe));
    }

    /**
     * Porte la date de pose d'une mise une seconde **après** la fermeture de
     * son marché, puis remet l'entité d'accord avec la base.
     */
    private function postDate(Bet $bet): void
    {
        $this->connection()->executeStatement(
            'UPDATE bet_bet SET placed_at = (SELECT closed_at + INTERVAL \'1 second\' FROM bet_market WHERE id = bet_bet.market_id) WHERE id = ?',
            [$bet->getId()->toRfc4122()],
        );

        $this->entityManager()->refresh($bet);
    }

    private function bet(Participant $bettor, Outcome $outcome, int $amount): Bet
    {
        return self::getContainer()->get(PlaceBet::class)($bettor, $outcome, $amount);
    }

    /** La mise de ce parieur sur ce marché — il n'en pose qu'une par test. */
    private function betOf(Market $market, Participant $bettor): Bet
    {
        $bets = self::getContainer()->get(BetRepository::class)->of($market, $bettor);

        self::assertCount(1, $bets);

        return $bets[0];
    }

    private function balance(Participant $bettor): int
    {
        return self::getContainer()->get(Wallet::class)->balance($bettor);
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * Ouvre une seconde connexion sur la même base et lui fait tenir la ligne
     * du marché jusqu'au démontage du test.
     */
    private function holdMarketRow(Market $market, string $mode): Connection
    {
        $this->rival = $this->secondConnection();
        $this->rival->beginTransaction();

        // Ce test-ci attend une attente : on la borne court, pour ne pas
        // imposer aux autres un budget taillé pour celui-là.
        $this->connection()->executeStatement(\sprintf("SET lock_timeout = '%s'", self::SHORT_LOCK_BUDGET));
        $this->rival->fetchOne(
            \sprintf('SELECT id FROM bet_market WHERE id = ? %s', $mode),
            [$market->getId()->toRfc4122()],
        );

        return $this->rival;
    }

    /** Ferme la ligne du marché en SQL, hors de l'entité chargée : celle-ci croit le guichet encore ouvert. */
    private function closeRowBehindOurBack(Market $market): void
    {
        $this->connection()->executeStatement(
            "UPDATE bet_market SET status = 'closed', closed_at = NOW(), version = version + 1 WHERE id = ?",
            [$market->getId()->toRfc4122()],
        );
    }

    /**
     * Le statut du marché tel que la base le porte, sans passer par l'entité
     * chargée — c'est justement la divergence entre les deux qu'on regarde.
     *
     * @return list<array<string, mixed>>
     */
    private function marketStatus(Market $market): array
    {
        return $this->connection()->fetchAllAssociative(
            'SELECT status FROM bet_market WHERE id = ?',
            [$market->getId()->toRfc4122()],
        );
    }

    /**
     * Le livre de comptes tel quel, ligne par ligne : il est append-only, donc
     * le comparer avant et après suffit à dire que rien n'y a été ajouté.
     *
     * @return list<array<string, mixed>>
     */
    private function ledgerKinds(Connection $connection): array
    {
        return $connection->fetchAllAssociative('SELECT id FROM bet_ledger_entry ORDER BY id');
    }

    /**
     * Une seconde connexion sur la même base — le seul moyen d'observer un
     * verrou, la suite fonctionnelle n'ayant qu'un processus.
     *
     * Les paramètres se relisent depuis le DSN plutôt que de se reprendre à
     * `Connection::getParams()`, dont le type ne survit pas à l'analyse ; le
     * nom de la base, lui, vient bien de la connexion en place, parce que
     * c'est la configuration de test qui lui ajoute son suffixe et non l'URL.
     */
    private function secondConnection(): Connection
    {
        $dsn = $_ENV['DATABASE_URL'] ?? null;
        $database = $this->connection()->getDatabase();

        self::assertIsString($dsn);
        self::assertIsString($database);

        $parameters = (new DsnParser(['postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql']))->parse($dsn);
        $parameters['dbname'] = $database;

        return DriverManager::getConnection($parameters);
    }

    private function open(): Market
    {
        return self::getContainer()->get(OpenMarket::class)(
            $this->event,
            SubjectType::Duel,
            Uuid::v7(),
            MarketKind::Winner,
            [
                OutcomeDraft::player('Alice', Uuid::v7()),
                OutcomeDraft::player('Bob', Uuid::v7()),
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

    private function connection(): Connection
    {
        return $this->entityManager()->getConnection();
    }

    /** Un parieur qui n'est d'aucun camp : il entre par l'évènement de domaine, donc avec sa cagnotte de départ. */
    private function bettor(string $nickname): Participant
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $participant = new Participant($this->event, Nickname::fromString($nickname), 'renard', ParticipantRole::Spectator);

        $entityManager->persist($participant);
        $entityManager->flush();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(
            new ParticipantJoined($participant->getId(), $this->event->getId(), $participant->getRole()),
        );

        return $participant;
    }
}
