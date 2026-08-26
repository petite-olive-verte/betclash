<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Domain\IdempotencyKey;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Domain\ReferenceType;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Service\Ledger;
use App\Module\Betting\Service\Wallet;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Event\ParticipantJoined;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Le livre de comptes : une cagnotte de départ à l'entrée, un solde qui n'est
 * qu'une somme, et une table que personne ne réécrit
 * (doc/01-architecture.md §1, doc/02-base-de-donnees.md §7).
 */
final class LedgerTest extends WebTestCase
{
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

        // `SchemaTool` ne connaît que les entités : le trigger de la migration
        // se pose à la main, sinon la suite testerait une table sans filet.
        foreach (LedgerGuard::install() as $sql) {
            $entityManager->getConnection()->executeStatement($sql);
        }

        $this->code = self::getContainer()->get(OlympiadeFixtures::class)->load()->getJoinCode()->value;

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();
    }

    #[TestDox('Entrer dans la partie crédite la cagnotte de départ')]
    public function testJoiningTheGameCreditsTheStartingWallet(): void
    {
        $this->joins('Bob');

        $bob = $this->participant('Bob');
        $entries = $this->entries();

        self::assertCount(1, $entries);
        self::assertSame(100, $entries[0]->getAmount());
        self::assertSame(LedgerKind::StartingTokens, $entries[0]->getKind());
        self::assertSame('+100 · cagnotte de départ', $entries[0]->getMemo());
        self::assertSame(100, $this->wallet()->balance($bob));
    }

    #[TestDox('Un spectateur entre avec la même cagnotte')]
    public function testASpectatorJoinsWithTheSameWallet(): void
    {
        $this->joins('Alice', role: 'spectator');

        self::assertSame(100, $this->wallet()->balance($this->participant('Alice')));
    }

    #[TestDox('La cagnotte de départ ne se crédite pas deux fois')]
    public function testTheStartingWalletIsNotCreditedTwice(): void
    {
        $this->joins('Bob');
        $bob = $this->participant('Bob');

        // Le message rejoué : un handler relancé, un `betclash:seed` repassé.
        self::getContainer()->get(MessageBusInterface::class)->dispatch(
            new ParticipantJoined($bob->getId(), $bob->getEvent()->getId(), $bob->getRole()),
        );

        self::assertCount(1, $this->entries());
        self::assertSame(100, $this->wallet()->balance($bob));
    }

    #[TestDox("Une clé prise rend l'écriture d'origine sans en créer une autre")]
    public function testATakenKeyReturnsTheOriginalEntryWithoutCreatingAnother(): void
    {
        $this->joins('Bob');
        $bob = $this->participant('Bob');

        $replay = $this->ledger()->append(new LedgerEntry(
            $bob->getEvent(),
            $bob,
            100,
            LedgerKind::StartingTokens,
            IdempotencyKey::startingTokens($bob->getId()),
            'une seconde tentative',
        ));

        self::assertSame('+100 · cagnotte de départ', $replay->getMemo());
        self::assertCount(1, $this->entries());
    }

    #[TestDox('Le solde est la somme du livre')]
    public function testTheBalanceIsTheSumOfTheLedger(): void
    {
        $this->joins('Bob');
        $bob = $this->participant('Bob');

        $this->ledger()->append(new LedgerEntry(
            $bob->getEvent(),
            $bob,
            -20,
            LedgerKind::BetStake,
            IdempotencyKey::fromString('stake:bet:'.Uuid::v7()->toRfc4122()),
            '−20 · mise sur Alice',
            ReferenceType::Bet,
            Uuid::v7(),
        ));

        self::assertSame(80, $this->wallet()->balance($bob));
    }

    #[TestDox('La maison écrit sans participant et ne touche aucun solde')]
    public function testTheHouseWritesWithoutParticipantAndTouchesNoBalance(): void
    {
        $this->joins('Bob');
        $bob = $this->participant('Bob');

        $seed = $this->ledger()->append(new LedgerEntry(
            $bob->getEvent(),
            null,
            -5,
            LedgerKind::HouseSeed,
            IdempotencyKey::fromString('house_seed:market:'.Uuid::v7()->toRfc4122()),
            '−5 · amorce',
            ReferenceType::Market,
            Uuid::v7(),
        ));

        self::assertNull($seed->getParticipant());
        self::assertSame(100, $this->wallet()->balance($bob));
    }

    #[TestDox("Le livre refuse qu'on réécrive une ligne")]
    public function testTheLedgerRefusesRewritingARow(): void
    {
        $this->joins('Bob');

        $this->expectException(DriverException::class);
        $this->expectExceptionMessageMatches('/append-only/');

        $this->connection()->executeStatement('UPDATE bet_ledger_entry SET amount = 1000');
    }

    #[TestDox("Le livre refuse qu'on en efface une")]
    public function testTheLedgerRefusesDeletingARow(): void
    {
        $this->joins('Bob');

        $this->expectException(DriverException::class);
        $this->expectExceptionMessageMatches('/append-only/');

        $this->connection()->executeStatement('DELETE FROM bet_ledger_entry');
    }

    #[TestDox("Le livre refuse qu'on le vide")]
    public function testTheLedgerRefusesBeingTruncated(): void
    {
        $this->joins('Bob');

        $this->expectException(DriverException::class);
        $this->expectExceptionMessageMatches('/append-only/');

        $this->connection()->executeStatement('TRUNCATE bet_ledger_entry');
    }

    #[TestDox("L'écran joueur lit le solde du livre, et pas la configuration")]
    public function testThePlayerScreenReadsTheBalanceFromTheLedgerNotTheConfig(): void
    {
        $this->joins('Bob');
        $bob = $this->participant('Bob');

        $this->ledger()->append(new LedgerEntry(
            $bob->getEvent(),
            $bob,
            -20,
            LedgerKind::BetStake,
            IdempotencyKey::fromString('stake:bet:'.Uuid::v7()->toRfc4122()),
            '−20 · mise sur Alice',
            ReferenceType::Bet,
            Uuid::v7(),
        ));

        $this->client->request('GET', '/e/'.$this->code);

        self::assertSelectorTextContains('.wallet', '80');
    }

    private function joins(string $nickname, string $avatar = 'renard', string $role = 'player'): void
    {
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'nickname' => $nickname,
            'avatar' => $avatar,
            'role' => $role,
        ]);
    }

    private function participant(string $nickname): Participant
    {
        $participant = self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Participant::class)
            ->findOneBy(['nickname' => $nickname]);

        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }

    /**
     * @return list<LedgerEntry>
     */
    private function entries(): array
    {
        return self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(LedgerEntry::class)
            ->findAll();
    }

    private function ledger(): Ledger
    {
        return self::getContainer()->get(Ledger::class);
    }

    private function wallet(): Wallet
    {
        return self::getContainer()->get(Wallet::class);
    }

    private function connection(): \Doctrine\DBAL\Connection
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }
}
