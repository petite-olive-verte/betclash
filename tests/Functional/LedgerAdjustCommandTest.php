<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\LedgerEntryRepository;
use App\Module\Betting\Service\Wallet;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Event\ParticipantJoined;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * L'ajustement manuel du livre de comptes (MVP-26, #27).
 *
 * Le livre est append-only : corriger, c'est ajouter une ligne de plus
 * (doc/01-architecture.md §1). La commande ne sait donc rien faire d'autre
 * qu'ajouter, et `doc/02-base-de-donnees.md` §6 ne l'accepte que « toujours
 * avec `memo` et `created_by` » — motif et signature obligatoires.
 */
final class LedgerAdjustCommandTest extends KernelTestCase
{
    private KernelInterface $testKernel;

    private Event $event;

    private Participant $alice;

    protected function setUp(): void
    {
        $this->testKernel = self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        foreach (LedgerGuard::install() as $sql) {
            $entityManager->getConnection()->executeStatement($sql);
        }

        $this->event = self::getContainer()->get(OlympiadeFixtures::class)->load();
        $this->alice = $this->player('Alice');
        $this->player('Arbitre');
    }

    #[TestDox('Un ajustement positif crédite la cagnotte et se dit')]
    public function testAPositiveAdjustmentCreditsTheWallet(): void
    {
        $before = $this->balance($this->alice);

        $tester = $this->adjusts(['montant' => '40', '--motif' => 'Mise perdue par la panne du hub.', '--par' => 'Arbitre']);

        $tester->assertCommandIsSuccessful();
        self::assertSame($before + 40, $this->balance($this->alice));
        self::assertStringContainsString((string) ($before + 40), $tester->getDisplay());
    }

    #[TestDox('Un ajustement négatif débite la cagnotte')]
    public function testANegativeAdjustmentDebitsTheWallet(): void
    {
        $before = $this->balance($this->alice);

        $this->adjusts(['montant' => '-15', '--motif' => 'Jetons crédités deux fois.', '--par' => 'Arbitre']);

        self::assertSame($before - 15, $this->balance($this->alice));
    }

    #[TestDox('Deux ajustements identiques comptent deux fois : rien ne se réécrit')]
    public function testTwoIdenticalAdjustmentsCountTwice(): void
    {
        $before = $this->balance($this->alice);

        $this->adjusts(['montant' => '10', '--motif' => 'Correction.', '--par' => 'Arbitre']);
        $this->adjusts(['montant' => '10', '--motif' => 'Correction.', '--par' => 'Arbitre']);

        self::assertSame($before + 20, $this->balance($this->alice));
        self::assertCount(2, $this->adjustments());
    }

    #[TestDox("L'écriture porte le motif et la signature du commissaire")]
    public function testTheEntryCarriesTheReasonAndTheSignature(): void
    {
        $this->adjusts(['montant' => '7', '--motif' => 'Lot du concours de bouchons.', '--par' => 'Arbitre']);

        $entries = $this->adjustments();

        self::assertCount(1, $entries);
        self::assertStringContainsString('Lot du concours de bouchons.', $entries[0]->getMemo());
        self::assertNotNull($entries[0]->getCreatedBy());
    }

    #[TestDox('Un ajustement de zéro jeton est refusé')]
    public function testAZeroAdjustmentIsRefused(): void
    {
        $tester = $this->adjusts(['montant' => '0', '--motif' => 'Pour voir.', '--par' => 'Arbitre']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertCount(0, $this->adjustments());
    }

    #[TestDox('Un ajustement sans motif est refusé')]
    public function testAnAdjustmentWithoutAReasonIsRefused(): void
    {
        $tester = $this->adjusts(['montant' => '10', '--par' => 'Arbitre']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('motif', $tester->getDisplay());
        self::assertCount(0, $this->adjustments());
    }

    #[TestDox('Un ajustement que personne ne signe est refusé')]
    public function testAnAdjustmentNobodySignsIsRefused(): void
    {
        $tester = $this->adjusts(['montant' => '10', '--motif' => 'Correction.']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertCount(0, $this->adjustments());
    }

    /**
     * @param array<string, string> $arguments
     */
    private function adjusts(array $arguments): CommandTester
    {
        $tester = new CommandTester((new Application($this->testKernel))->find('betclash:ledger:adjust'));
        $tester->execute($arguments + [
            'code' => $this->event->getJoinCode()->value,
            'pseudo' => 'Alice',
        ]);

        return $tester;
    }

    /** @return list<LedgerEntry> */
    private function adjustments(): array
    {
        /** @var list<LedgerEntry> $entries */
        $entries = self::getContainer()->get(LedgerEntryRepository::class)
            ->findBy(['kind' => LedgerKind::ManualAdjustment]);

        return $entries;
    }

    private function balance(Participant $participant): int
    {
        return self::getContainer()->get(Wallet::class)->balance($participant);
    }

    private function player(string $nickname): Participant
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $participant = new Participant($this->event, Nickname::fromString($nickname), 'renard', ParticipantRole::Player);
        $entityManager->persist($participant);
        $entityManager->flush();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(
            new ParticipantJoined($participant->getId(), $this->event->getId(), ParticipantRole::Player),
        );

        return $participant;
    }
}
