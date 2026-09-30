<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Entity\TeamRound;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use DoctrineMigrations\Version20260930150000;
use PHPUnit\Framework\Attributes\TestDox;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * La migration qui fait disparaître le format « Les deux » (#149, ADR-031).
 *
 * Aucune migration de données n'avait de test : la CI ne les rejoue que sur une
 * base vide. Celle-ci réécrit des votes et des tours, donc on la joue ici sur
 * des lignes posées comme une partie d'avant #149 les aurait laissées.
 */
final class SplitBothGamesMigrationTest extends KernelTestCase
{
    private Event $event;

    private Connection $connection;

    private Participant $sponsor;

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
        $this->sponsor = $this->player('Noé');
    }

    #[TestDox('Un jeu « Les deux » approuvé devient 1v1, et reçoit un jumeau « … en équipe » au même parrain')]
    public function testAnApprovedBothGameBecomesOneVersusOneAndGetsATeamTwin(): void
    {
        $this->bothGame('Pétanque', 'approved', $this->sponsor);

        $this->migrates();

        self::assertSame(['duel', 'approved', $this->sponsor->getId()->toRfc4122()], $this->game('Pétanque'));
        self::assertSame(['team', 'approved', $this->sponsor->getId()->toRfc4122()], $this->game('Pétanque en équipe'));
        // Le proposeur aussi : `Game::approve()` le recopie en parrain, donc
        // une remise au catalogue garde le même.
        self::assertSame(
            $this->sponsor->getId()->toRfc4122(),
            self::text($this->connection->fetchOne("SELECT proposed_by FROM game_game WHERE name = 'Pétanque en équipe'")),
        );
        self::assertSame(
            ['Des boules.', 'On lance.', 'Le plus près.', '6'],
            \array_map(self::text(...), \array_values((array) $this->connection->fetchAssociative(
                "SELECT material, rules, win_condition, leg_duration_min::text AS minutes FROM game_game WHERE name = 'Pétanque en équipe'",
            ))),
        );
        self::assertSame(0, $this->countWhere("format = 'both'"));
    }

    #[TestDox('Un jeu « Les deux » retiré, proposé ou refusé devient 1v1, sans jumeau')]
    public function testABothGameThatWasNotApprovedBecomesOneVersusOneWithoutATwin(): void
    {
        $this->bothGame('Quilles', 'retired');
        $this->bothGame('Billes', 'proposed');
        $this->bothGame('Toupies', 'rejected');

        $this->migrates();

        self::assertSame(['duel', 'retired', null], $this->game('Quilles'));
        self::assertSame(['duel', 'proposed', null], $this->game('Billes'));
        self::assertSame(['duel', 'rejected', null], $this->game('Toupies'));
        self::assertSame(0, $this->countWhere("name LIKE '% en équipe' AND name IN ('Quilles en équipe', 'Billes en équipe', 'Toupies en équipe')"));
    }

    #[TestDox('Le côté équipe suit le jumeau, le côté duel reste au jeu 1v1')]
    public function testTheTeamSideFollowsTheTwinAndTheDuelSideStaysOnTheOneVersusOneGame(): void
    {
        $original = $this->bothGame('Pétanque', 'approved');
        [$round, $match] = $this->teamRoundOn($original);
        $saturdayBallot = $this->vote('duel_games', $original);
        $sundayBallot = $this->vote('team_games', $original);

        $this->migrates();

        $twin = $this->idOf('Pétanque en équipe');

        self::assertSame($twin, $this->column('team_round', 'game_id', $round));
        self::assertSame($twin, $this->column('team_match', 'game_id', $match));
        self::assertSame($twin, $this->column('game_vote', 'game_id', $sundayBallot));
        self::assertSame($original->toRfc4122(), $this->column('game_vote', 'game_id', $saturdayBallot));
    }

    #[TestDox('Le bulletin d\'un scrutin sans portée reste au jeu 1v1')]
    public function testTheBallotOfAScopelessVoteStaysOnTheOneVersusOneGame(): void
    {
        $original = $this->bothGame('Pétanque', 'approved');
        $ballot = $this->vote('duel_games', $original);
        // Un scrutin sans portée soumet tout le catalogue : rien ne dit de
        // quel côté le votant a pensé, et le jeu d'origine est le 1v1.
        $this->connection->executeStatement(
            "UPDATE core_phase SET settings = '{}' WHERE id = (SELECT phase_id FROM game_vote WHERE id = ?)",
            [$ballot],
        );

        $this->migrates();

        self::assertSame($original->toRfc4122(), $this->column('game_vote', 'game_id', $ballot));
    }

    #[TestDox('La conversion n\'écrit rien au livre de comptes')]
    public function testTheConversionWritesNothingToTheLedger(): void
    {
        $this->bothGame('Pétanque', 'approved', $this->sponsor);
        $before = self::int($this->connection->fetchOne('SELECT COUNT(*) FROM bet_ledger_entry'));

        $this->migrates();

        self::assertSame($before, self::int($this->connection->fetchOne('SELECT COUNT(*) FROM bet_ledger_entry')));
    }

    #[TestDox('Un nom de jumeau déjà pris arrête la migration avant qu\'elle écrive, et le nomme')]
    public function testATwinNameAlreadyTakenStopsTheMigrationBeforeItWrites(): void
    {
        $this->bothGame('Pétanque', 'approved');
        $this->bothGame('Pétanque en équipe', 'retired');

        try {
            $this->migrates();
            self::fail('La migration a écrit par-dessus un nom déjà pris.');
        } catch (AbortMigration $stop) {
            self::assertStringContainsString('« Pétanque en équipe »', $stop->getMessage());
            // La partie se nomme par son nom, pas par un identifiant.
            self::assertStringContainsString($this->event->getName(), $stop->getMessage());
        }

        self::assertSame(2, $this->countWhere("format = 'both'"));
    }

    #[TestDox('Un nom de jumeau trop long arrête la migration, et le nomme')]
    public function testATwinNameTooLongStopsTheMigration(): void
    {
        $long = \str_repeat('Lancer ', 8);
        $this->bothGame($long, 'approved');

        try {
            $this->migrates();
            self::fail('La migration a écrit un nom de jumeau trop long.');
        } catch (AbortMigration $stop) {
            self::assertStringContainsString('60 caractères', $stop->getMessage());
            self::assertStringContainsString($this->event->getName(), $stop->getMessage());
        }
    }

    #[TestDox('Une base sans jeu « Les deux » passe sans rien changer')]
    public function testADatabaseWithoutABothGamePassesWithoutChangingAnything(): void
    {
        $before = self::int($this->connection->fetchOne('SELECT COUNT(*) FROM game_game'));

        $this->migrates();

        self::assertSame($before, self::int($this->connection->fetchOne('SELECT COUNT(*) FROM game_game')));
    }

    private function migrates(): void
    {
        // Doctrine charge ses migrations lui-même : elles ne sont pas dans
        // l'autoload de Composer.
        require_once \dirname(__DIR__, 2).'/migrations/Version20260930150000.php';

        $migration = new Version20260930150000($this->connection, new NullLogger());
        $migration->up(new Schema());

        foreach ($migration->getSql() as $query) {
            // La migration ne passe que des paramètres nommés, tous des chaînes.
            /** @var array<string, string> $parameters */
            $parameters = $query->getParameters();

            $this->connection->executeStatement($query->getStatement(), $parameters);
        }
    }

    /** Un jeu au format « Les deux », posé en SQL : l'énumération ne le connaît plus. */
    private function bothGame(string $name, string $status, ?Participant $sponsor = null): Uuid
    {
        $id = Uuid::v7();

        $this->connection->insert('game_game', [
            'id' => $id->toRfc4122(),
            'event_id' => $this->event->getId()->toRfc4122(),
            'name' => $name,
            'material' => 'Des boules.',
            'rules' => 'On lance.',
            'win_condition' => 'Le plus près.',
            'format' => 'both',
            'leg_duration_min' => 6,
            'status' => $status,
            'proposed_by' => $sponsor?->getId()->toRfc4122(),
            'sponsor_id' => $sponsor?->getId()->toRfc4122(),
        ]);

        return $id;
    }

    /**
     * Un tour d'équipes et son match, posés sur ce jeu.
     *
     * @return array{string, string}
     */
    private function teamRoundOn(Uuid $gameId): array
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $phase = $this->phase(PhaseKind::TeamMatches);

        $alice = new Team($this->event, $this->player('Alice'), 1);
        $bob = new Team($this->event, $this->player('Bob'), 2);
        $round = new TeamRound($phase, 1, $gameId);
        $match = new TeamMatch($phase, 1, $alice, $bob, $gameId, 3, $round);

        foreach ([$alice, $bob, $round, $match] as $entity) {
            $entityManager->persist($entity);
        }

        $entityManager->flush();

        return [$round->getId()->toRfc4122(), $match->getId()->toRfc4122()];
    }

    /**
     * Un bulletin sur ce jeu, dans le scrutin de cette portée.
     *
     * Le programme d'avant #149 avait deux scrutins, un par format ; celui des
     * fixtures n'en a plus qu'un, sur tout le catalogue. Le scrutin de la
     * portée demandée est donc posé ici quand il manque, comme une partie de
     * l'époque l'aurait eu.
     */
    private function vote(string $scope, Uuid $gameId): string
    {
        $phaseId = $this->connection->fetchOne(
            "SELECT id FROM core_phase WHERE event_id = ? AND kind = 'vote' AND settings->>'scope' = ?",
            [$this->event->getId()->toRfc4122(), $scope],
        );

        if (false === $phaseId) {
            $phaseId = Uuid::v7()->toRfc4122();
            $this->connection->executeStatement(
                "INSERT INTO core_phase (id, event_id, position, kind, label, status, settings)
                 SELECT ?, ?, COALESCE(MAX(position), 0) + 1, 'vote', ?, 'pending', ? FROM core_phase WHERE event_id = ?",
                [$phaseId, $this->event->getId()->toRfc4122(), 'Scrutin '.$scope, \json_encode(['scope' => $scope], \JSON_THROW_ON_ERROR), $this->event->getId()->toRfc4122()],
            );
        }

        $id = Uuid::v7()->toRfc4122();

        $this->connection->insert('game_vote', [
            'id' => $id,
            'event_id' => $this->event->getId()->toRfc4122(),
            'phase_id' => self::text($phaseId),
            'voter_id' => $this->player('Votant '.$scope)->getId()->toRfc4122(),
            'game_id' => $gameId->toRfc4122(),
            'rank' => 1,
            'cast_at' => '2026-10-10 20:00:00+02',
        ]);

        return $id;
    }

    /** @return array{string, string, ?string} format, statut, parrain */
    private function game(string $name): array
    {
        $row = $this->connection->fetchAssociative('SELECT format, status, sponsor_id FROM game_game WHERE name = ?', [$name]);
        self::assertIsArray($row, \sprintf('Aucun jeu ne s\'appelle « %s ».', $name));

        return [self::text($row['format']), self::text($row['status']), null === $row['sponsor_id'] ? null : self::text($row['sponsor_id'])];
    }

    private function idOf(string $name): string
    {
        return self::text($this->connection->fetchOne('SELECT id FROM game_game WHERE name = ?', [$name]));
    }

    private function column(string $table, string $column, string $id): string
    {
        return self::text($this->connection->fetchOne(\sprintf('SELECT %s FROM %s WHERE id = ?', $column, $table), [$id]));
    }

    private function countWhere(string $condition): int
    {
        return self::int($this->connection->fetchOne('SELECT COUNT(*) FROM game_game WHERE '.$condition));
    }

    private static function int(mixed $value): int
    {
        self::assertIsNumeric($value);

        return (int) $value;
    }

    private static function text(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    private function phase(PhaseKind $kind): Phase
    {
        foreach ($this->event->getPhases() as $phase) {
            if ($kind === $phase->getKind()) {
                return $phase;
            }
        }

        self::fail(\sprintf('Le programme ne compte aucune phase « %s ».', $kind->value));
    }

    private function player(string $nickname): Participant
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $participant = new Participant($this->event, Nickname::fromString($nickname), 'renard', ParticipantRole::Player);
        $entityManager->persist($participant);
        $entityManager->flush();

        return $participant;
    }
}
