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
        foreach (LedgerGuard::pose() as $sql) {
            $entityManager->getConnection()->executeStatement($sql);
        }

        $this->code = self::getContainer()->get(OlympiadeFixtures::class)->load()->getJoinCode()->value;

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();
    }

    public function testEntrerDansLaPartieCrediteLaCagnotteDeDepart(): void
    {
        $this->rejoint('Bob');

        $bob = $this->participant('Bob');
        $entrees = $this->entrees();

        self::assertCount(1, $entrees);
        self::assertSame(100, $entrees[0]->getAmount());
        self::assertSame(LedgerKind::StartingTokens, $entrees[0]->getKind());
        self::assertSame('+100 · cagnotte de départ', $entrees[0]->getMemo());
        self::assertSame(100, $this->wallet()->balance($bob));
    }

    public function testUnSpectateurEntreAvecLaMemeCagnotte(): void
    {
        $this->rejoint('Alice', role: 'spectator');

        self::assertSame(100, $this->wallet()->balance($this->participant('Alice')));
    }

    public function testLaCagnotteDeDepartNeSeCreditePasDeuxFois(): void
    {
        $this->rejoint('Bob');
        $bob = $this->participant('Bob');

        // Le message rejoué : un handler relancé, un `betclash:seed` repassé.
        self::getContainer()->get(MessageBusInterface::class)->dispatch(
            new ParticipantJoined($bob->getId(), $bob->getEvent()->getId(), $bob->getRole()),
        );

        self::assertCount(1, $this->entrees());
        self::assertSame(100, $this->wallet()->balance($bob));
    }

    public function testUneClePriseRendLEcritureDOrigineSansEnCreerUneAutre(): void
    {
        $this->rejoint('Bob');
        $bob = $this->participant('Bob');

        $rejeu = $this->ledger()->append(new LedgerEntry(
            $bob->getEvent(),
            $bob,
            100,
            LedgerKind::StartingTokens,
            IdempotencyKey::startingTokens($bob->getId()),
            'une seconde tentative',
        ));

        self::assertSame('+100 · cagnotte de départ', $rejeu->getMemo());
        self::assertCount(1, $this->entrees());
    }

    public function testLeSoldeEstLaSommeDuLivre(): void
    {
        $this->rejoint('Bob');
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

    public function testLaMaisonEcritSansParticipantEtNeToucheAucunSolde(): void
    {
        $this->rejoint('Bob');
        $bob = $this->participant('Bob');

        $amorce = $this->ledger()->append(new LedgerEntry(
            $bob->getEvent(),
            null,
            -5,
            LedgerKind::HouseSeed,
            IdempotencyKey::fromString('house_seed:market:'.Uuid::v7()->toRfc4122()),
            '−5 · amorce',
            ReferenceType::Market,
            Uuid::v7(),
        ));

        self::assertNull($amorce->getParticipant());
        self::assertSame(100, $this->wallet()->balance($bob));
    }

    public function testLeLivreRefuseQuOnReecriveUneLigne(): void
    {
        $this->rejoint('Bob');

        $this->expectException(DriverException::class);
        $this->expectExceptionMessageMatches('/append-only/');

        $this->connexion()->executeStatement('UPDATE bet_ledger_entry SET amount = 1000');
    }

    public function testLeLivreRefuseQuOnEnEffaceUne(): void
    {
        $this->rejoint('Bob');

        $this->expectException(DriverException::class);
        $this->expectExceptionMessageMatches('/append-only/');

        $this->connexion()->executeStatement('DELETE FROM bet_ledger_entry');
    }

    public function testLeLivreRefuseQuOnLeVide(): void
    {
        $this->rejoint('Bob');

        $this->expectException(DriverException::class);
        $this->expectExceptionMessageMatches('/append-only/');

        $this->connexion()->executeStatement('TRUNCATE bet_ledger_entry');
    }

    public function testLEcranJoueurLitLeSoldeDuLivreEtPasLaConfiguration(): void
    {
        $this->rejoint('Bob');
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

        self::assertSelectorTextContains('.cagnotte', '80');
    }

    private function rejoint(string $pseudo, string $avatar = 'renard', string $role = 'player'): void
    {
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'pseudo' => $pseudo,
            'avatar' => $avatar,
            'role' => $role,
        ]);
    }

    private function participant(string $pseudo): Participant
    {
        $participant = self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Participant::class)
            ->findOneBy(['nickname' => $pseudo]);

        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }

    /**
     * @return list<LedgerEntry>
     */
    private function entrees(): array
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

    private function connexion(): \Doctrine\DBAL\Connection
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }
}
