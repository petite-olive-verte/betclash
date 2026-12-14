<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Event\ParticipantJoined;
use App\Module\Core\Service\ChangePhase;
use App\Module\Core\Service\RestartEvent;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Event\DuelAnnounced;
use App\Module\Duels\Service\RecordLeg;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Entity\TeamMember;
use App\Tests\Support\PublishesTeamRounds;
use App\Tests\Support\StartsTheGame;
use App\Tests\Support\UsesTheEditionRules;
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
 * L'export d'une partie en JSON (MVP-26, #27,
 * doc/03-flow-partie.md §9 — « archivage et re-simuler »).
 *
 * La partie se retrouve **quel que soit son statut** : c'est une fois le
 * week-end fini qu'on archive, et la porte des joueurs refuse justement une
 * partie finie ou archivée.
 *
 * Ce qui sort : la configuration, les participants, les jeux, les tours et
 * leurs duels, les marchés et leurs mises, le livre de comptes, les
 * sanctions, les votes, les titres. Ce qui ne sort pas : les sessions.
 */
final class ExportCommandTest extends KernelTestCase
{
    use PublishesTeamRounds;

    use StartsTheGame;
    use UsesTheEditionRules;

    private KernelInterface $testKernel;

    private Event $event;

    private Participant $alice;

    private Participant $bob;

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
        $this->bob = $this->player('Bob');

        self::startTheGame($this->event);
    }

    #[TestDox('L\'export porte la partie, ses participants et son livre de comptes')]
    public function testTheExportCarriesTheEventItsParticipantsAndItsLedger(): void
    {
        $participants = $this->at('participants');

        self::assertSame($this->event->getJoinCode()->value, $this->at('event.joinCode'));
        self::assertIsArray($participants);
        self::assertSame(['Alice', 'Bob'], \array_column($participants, 'nickname'));
        self::assertNotEmpty($this->at('ledger'));
        self::assertNotEmpty($this->at('games'));
        self::assertNotEmpty($this->at('phases'));

        // Le dimanche a sa place dans l'archive, même quand il n'a pas eu
        // lieu : une clé absente et une clé vide ne disent pas la même chose
        // à qui re-simule.
        self::assertSame([], $this->at('teams'));
        self::assertSame([], $this->at('teamRounds'));
        self::assertSame([], $this->at('teamMatches'));
        self::assertSame([], $this->at('penalties'));
        self::assertSame([], $this->at('titles'));
    }

    #[TestDox('Les duels sortent avec leurs manches et leurs points')]
    public function testDuelsComeOutWithTheirLegsAndPoints(): void
    {
        $this->settleADuel();

        self::assertCount(1, (array) $this->at('rounds'));
        self::assertSame('settled', $this->at('rounds.0.duels.0.status'));
        self::assertSame('Alice', $this->at('rounds.0.duels.0.winner'));
        self::assertCount(3, (array) $this->at('rounds.0.duels.0.legs'));
        self::assertSame(4, $this->at('rounds.0.duels.0.pointsA'));
    }

    #[TestDox('Les tours d\'équipes sortent avec leur jeu, et chaque match avec son tour et ses relaxations')]
    public function testTeamRoundsComeOutWithTheirGameAndEachMatchWithItsRoundAndRelaxations(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        foreach ([$this->alice, $this->bob] as $seed => $captain) {
            $team = new Team($this->event, $captain, $seed + 1);
            $entityManager->persist($team);
            $entityManager->persist(new TeamMember($team, $captain));
        }

        $entityManager->flush();

        $phases = self::getContainer()->get(ChangePhase::class);

        while (PhaseKind::TeamMatches !== $this->event->getActivePhase()?->getKind()) {
            $phases->next($this->event);
        }

        // Deux équipes : le cercle n'a qu'un tour, donc le deuxième jeu les
        // oppose à nouveau, et le match porte sa revanche.
        [$first] = self::publishTeamRounds($this->event, 2);
        $game = self::getContainer()->get(CatalogueReaderInterface::class)->forTeams($this->event)[0];

        self::assertCount(2, (array) $this->at('teamRounds'));
        self::assertSame(1, $this->at('teamRounds.0.number'));
        self::assertSame($game->id->toRfc4122(), $this->at('teamRounds.0.gameId'));
        self::assertSame($first->getRound()?->getId()->toRfc4122(), $this->at('teamRounds.0.id'));

        self::assertSame($this->at('teamRounds.0.id'), $this->at('teamMatches.0.roundId'));
        self::assertSame([], $this->at('teamMatches.0.relaxations'));
        self::assertSame($this->at('teamRounds.1.id'), $this->at('teamMatches.1.roundId'));
        self::assertSame(['rematch'], $this->at('teamMatches.1.relaxations'));
    }

    #[TestDox('Un match du round robin d\'avant sort sans tour')]
    public function testAMatchOfTheFormerRoundRobinComesOutWithoutARound(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $teams = [];

        foreach ([$this->alice, $this->bob] as $seed => $captain) {
            $teams[] = $team = new Team($this->event, $captain, $seed + 1);
            $entityManager->persist($team);
            $entityManager->persist(new TeamMember($team, $captain));
        }

        $phases = self::getContainer()->get(ChangePhase::class);

        while (PhaseKind::TeamMatches !== $this->event->getActivePhase()?->getKind()) {
            $phases->next($this->event);
        }

        // Posé d'un bloc à l'activation, avant #148 : pas de tour.
        $phase = $this->event->getActivePhase();
        self::assertNotNull($phase);
        $game = self::getContainer()->get(CatalogueReaderInterface::class)->forTeams($this->event)[0];
        $entityManager->persist(new TeamMatch($phase, 1, $teams[0], $teams[1], $game->id, 2));
        $entityManager->flush();

        self::assertSame([], $this->at('teamRounds'));
        self::assertNull($this->at('teamMatches.0.roundId'));
        self::assertSame([], $this->at('teamMatches.0.relaxations'));
    }

    #[TestDox('Les mises sortent sous leur marché')]
    public function testBetsComeOutUnderTheirMarket(): void
    {
        $this->settleADuel();

        self::assertNotEmpty($this->at('markets'));
        self::assertNotNull($this->at('markets.0.bets'));
    }

    #[TestDox('Aucune session ne sort : une archive ne rejoue pas l\'identité d\'un joueur')]
    public function testNoSessionComesOut(): void
    {
        $export = \json_decode($this->raw(), true);

        self::assertIsArray($export);
        self::assertArrayNotHasKey('sessions', $export);
        self::assertStringNotContainsString('session', \strtolower($this->raw()));
    }

    #[TestDox('L\'export s\'écrit dans un fichier quand on lui en donne un')]
    public function testTheExportWritesToAFileWhenGivenOne(): void
    {
        $path = \sys_get_temp_dir().'/betclash-export-test.json';
        @\unlink($path);

        $tester = $this->exporting(['--sortie' => $path]);

        $tester->assertCommandIsSuccessful();
        self::assertFileExists($path);
        self::assertIsArray(\json_decode((string) \file_get_contents($path), true));

        \unlink($path);
    }

    #[TestDox('Une partie que le lobby refuse s\'exporte quand même')]
    public function testAnEventTheLobbyRefusesIsStillExported(): void
    {
        // `EventFinder::joinable()` est la porte des joueurs : elle ne connaît
        // que `open` et `running`. L'archiviste, lui, arrive après — et il ne
        // doit pas se heurter à cette porte-là.
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $draft = new Event(
            'Olympiade de rattrapage',
            '2026',
            'olympiade-rattrapage',
            'Europe/Paris',
            new \DateTimeImmutable('2026-10-10 10:00:00'),
            null,
            JoinCode::fromString('ZUTZUT'),
            self::theEditionRules(),
        );
        $entityManager->persist($draft);
        $entityManager->flush();

        $tester = new CommandTester((new Application($this->testKernel))->find('betclash:export'));
        $tester->execute(['code' => 'ZUTZUT']);

        $tester->assertCommandIsSuccessful();
    }

    #[TestDox('Une partie finie s\'exporte : c\'est même le moment')]
    public function testAFinishedEventIsExported(): void
    {
        // Aucun chemin du domaine ne pose encore `finished` — rien dans le MVP
        // ne clôt une partie (#27). L'état est donc posé en SQL, faute de
        // mieux : c'est le statut que vise l'archivage, et le laisser hors
        // test reviendrait à ne jamais prouver ce que la commande promet.
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->getConnection()->executeStatement(
            'UPDATE core_event SET status = :status WHERE id = :id',
            ['status' => EventStatus::Finished->value, 'id' => $this->event->getId()->toRfc4122()],
        );
        $entityManager->clear();

        self::assertSame(EventStatus::Finished->value, $this->at('event.status'));
        self::assertNotEmpty($this->at('participants'));
    }

    #[TestDox('Une partie archivée par une relance s\'exporte par son slug')]
    public function testAnEventArchivedByARestartIsExportedByItsSlug(): void
    {
        // La relance prend le code de partie de l'ancienne, pour que téléphones
        // et mur gardent leur adresse (#147). Ce code ne désigne donc plus
        // l'archive, et son slug est la seule poignée qui reste — sans quoi le
        // livre de comptes d'une répétition serait perdu.
        $slug = $this->event->getSlug();
        self::getContainer()->get(RestartEvent::class)($this->event);

        $tester = new CommandTester((new Application($this->testKernel))->find('betclash:export'));
        $tester->execute(['code' => $slug.'-r1']);

        $tester->assertCommandIsSuccessful();

        $exported = \json_decode($tester->getDisplay(), true);
        self::assertIsArray($exported);
        self::assertIsArray($exported['event']);
        self::assertSame(EventStatus::Archived->value, $exported['event']['status']);
        self::assertSame($slug.'-r1', $exported['event']['slug']);
    }

    #[TestDox('Un code inconnu est refusé')]
    public function testAnUnknownCodeIsRefused(): void
    {
        $tester = new CommandTester((new Application($this->testKernel))->find('betclash:export'));
        $tester->execute(['code' => 'ZZZZZZ']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
    }

    /**
     * Le JSON relu comme le lira l'archiviste : par un chemin de clés, sans
     * rien savoir des entités qui l'ont produit.
     */
    private function at(string $path): mixed
    {
        $value = \json_decode($this->raw(), true);

        foreach (\explode('.', $path) as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }

    private function raw(): string
    {
        return $this->exporting([])->getDisplay();
    }

    /**
     * @param array<string, string> $arguments
     */
    private function exporting(array $arguments): CommandTester
    {
        $tester = new CommandTester((new Application($this->testKernel))->find('betclash:export'));
        $tester->execute($arguments + ['code' => $this->event->getJoinCode()->value]);

        return $tester;
    }

    private function settleADuel(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $phase = $this->event->getPhases()[0];
        self::assertNotNull($phase);

        $game = self::getContainer()->get(CatalogueReaderInterface::class)->forDuels($this->event)[0];

        $round = Round::published($this->event, $phase, 1, $game->id);
        $entityManager->persist($round);

        $duel = Duel::announce($round, $this->alice, $this->bob, $game->id, 1, 3);
        $entityManager->persist($duel);
        $entityManager->flush();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DuelAnnounced(
            $duel->getId(),
            $this->event->getId(),
            $this->alice->getId(),
            'Alice',
            $this->bob->getId(),
            'Bob',
            jokerId: null,
            opensBets: true,
        ));

        $recordLeg = self::getContainer()->get(RecordLeg::class);
        $recordLeg($duel, $this->alice, $this->alice);
        $recordLeg($duel, $this->alice, $this->alice);
        $recordLeg($duel, $this->alice, $this->alice);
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
