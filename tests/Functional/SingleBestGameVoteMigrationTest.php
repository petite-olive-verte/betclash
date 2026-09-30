<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Entity\Event;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use DoctrineMigrations\Version20260930180000;
use PHPUnit\Framework\Attributes\TestDox;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * La migration qui ne laisse qu'un vote du meilleur jeu, le dimanche soir
 * (décision de l'organisateur du 30 septembre 2026).
 *
 * Elle réécrit des programmes : on la joue ici sur le programme à six phases
 * que les parties d'avant portaient.
 */
final class SingleBestGameVoteMigrationTest extends KernelTestCase
{
    private Event $event;

    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        foreach (LedgerGuard::install() as $sql) {
            $entityManager->getConnection()->executeStatement($sql);
        }

        $this->event = self::getContainer()->get(OlympiadeFixtures::class)->load();
        $this->connection = $entityManager->getConnection();
        $this->oldProgramme();
    }

    #[TestDox('Un programme pas encore lancé perd le vote du samedi, et celui du dimanche porte sur tout le catalogue')]
    public function testAProgrammeNotYetStartedLosesTheSaturdayBallot(): void
    {
        $this->migrates();

        self::assertSame([
            [1, 'duels', 'Samedi — duels', null],
            [2, 'draft', 'Samedi soir — draft', null],
            [3, 'team_matches', "Dimanche — matchs d'équipe", null],
            [4, 'vote', 'Dimanche soir — vote du meilleur jeu', 'all_games'],
            [5, 'ceremony', 'Dimanche soir — remise des prix', null],
        ], $this->programme());
    }

    #[TestDox('Une partie dont le vote du samedi s\'est ouvert garde son programme')]
    public function testAGameWhoseSaturdayBallotOpenedKeepsItsProgramme(): void
    {
        $this->connection->executeStatement("UPDATE core_phase SET status = 'closed' WHERE position = 1");
        $this->connection->executeStatement("UPDATE core_phase SET status = 'active' WHERE position = 2");
        $before = $this->programme();

        $this->migrates();

        self::assertCount(6, $before);
        self::assertSame($before, $this->programme());
    }

    #[TestDox('Un vote du dimanche renommé garde son nom, et prend quand même tout le catalogue')]
    public function testARenamedSundayBallotKeepsItsName(): void
    {
        $this->connection->executeStatement("UPDATE core_phase SET label = 'Le grand vote' WHERE position = 5");

        $this->migrates();

        self::assertSame([4, 'vote', 'Le grand vote', 'all_games'], $this->programme()[3]);
    }

    /** Le programme à six phases des parties d'avant, posé en SQL. */
    private function oldProgramme(): void
    {
        $event = $this->event->getId()->toRfc4122();
        $this->connection->executeStatement('DELETE FROM core_phase WHERE event_id = ?', [$event]);

        foreach ([
            ['duels', 'Samedi — duels', []],
            ['vote', 'Samedi soir — meilleur jeu de duel', ['scope' => 'duel_games']],
            ['draft', 'Samedi soir — draft', []],
            ['team_matches', "Dimanche — matchs d'équipe", []],
            ['vote', "Dimanche — meilleur jeu d'équipe", ['scope' => 'team_games']],
            ['ceremony', 'Dimanche soir — remise des prix', []],
        ] as $index => [$kind, $label, $settings]) {
            $this->connection->insert('core_phase', [
                'id' => Uuid::v7()->toRfc4122(),
                'event_id' => $event,
                'position' => $index + 1,
                'kind' => $kind,
                'label' => $label,
                'status' => 'pending',
                'settings' => \json_encode($settings, \JSON_THROW_ON_ERROR),
            ]);
        }
    }

    /** @return list<array{int, string, string, ?string}> position, nature, libellé, portée */
    private function programme(): array
    {
        /** @var list<array{position: int|string, kind: string, label: string, scope: ?string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            "SELECT position, kind, label, settings->>'scope' AS scope FROM core_phase WHERE event_id = ? ORDER BY position",
            [$this->event->getId()->toRfc4122()],
        );

        return \array_map(
            static fn (array $row): array => [(int) $row['position'], $row['kind'], $row['label'], $row['scope']],
            $rows,
        );
    }

    private function migrates(): void
    {
        // Doctrine charge ses migrations lui-même : elles ne sont pas dans
        // l'autoload de Composer.
        require_once \dirname(__DIR__, 2).'/migrations/Version20260930180000.php';

        $migration = new Version20260930180000($this->connection, new NullLogger());
        $migration->up(new Schema());

        foreach ($migration->getSql() as $query) {
            /** @var array<string, int|string> $parameters */
            $parameters = $query->getParameters();

            $this->connection->executeStatement($query->getStatement(), $parameters);
        }
    }
}
