<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\LedgerEntryRepository;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Service\ChangePhase;
use App\Module\Games\Domain\Exception\GameRefused;
use App\Module\Games\Domain\GameFormat;
use App\Module\Games\Domain\GameStatus;
use App\Module\Games\Entity\Game;
use App\Module\Games\Service\AddGame;
use App\Module\Games\Service\ApproveGame;
use App\Module\Games\Service\RetireGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * La garde du catalogue, au seam des services (MVP-23b, #98, ADR-017).
 *
 * L'écran retire les gestes qu'il ne peut plus offrir, mais la règle ne doit pas
 * dépendre de l'écran par lequel on passe : c'est ici qu'on vérifie qu'elle
 * tient quand les services sont appelés directement.
 */
final class CatalogueGuardTest extends KernelTestCase
{
    private Event $event;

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
        $this->player('Chloé');
        $this->player('Malo');
    }

    #[TestDox("L'inscription d'un jeu est refusée quand la partie est lancée")]
    public function testAddingAGameIsRefusedOnceTheEventIsRunning(): void
    {
        $this->starts();

        $this->expectException(GameRefused::class);
        $this->expectExceptionMessage('La partie est lancée');

        self::getContainer()->get(AddGame::class)($this->event, $this->draft());
    }

    #[TestDox("L'approbation d'un jeu est refusée quand la partie est lancée")]
    public function testApprovingAGameIsRefusedOnceTheEventIsRunning(): void
    {
        $game = $this->game('Ricochets de bouchon');
        $this->starts();

        $this->expectException(GameRefused::class);
        $this->expectExceptionMessage('La partie est lancée');

        self::getContainer()->get(ApproveGame::class)($game);
    }

    #[TestDox('Le retrait est refusé quand la partie est lancée')]
    public function testRetiringIsRefusedOnceTheEventIsRunning(): void
    {
        $game = $this->game('Ricochets de bouchon');
        $this->starts();

        $this->expectException(GameRefused::class);
        $this->expectExceptionMessage('La partie est lancée');

        self::getContainer()->get(RetireGame::class)($game);
    }

    #[TestDox("Une partie finie n'a pas de catalogue à modifier, et ne paie aucune prime")]
    public function testAFinishedEventHasNoCatalogueToChangeAndPaysNoReward(): void
    {
        // La garde porte sur « la partie est ouverte », et non sur « elle n'est
        // pas lancée » : une partie finie n'est pas lancée non plus, et la
        // laisser passer verserait une prime de validation des mois après.
        // Aucun écran n'y mène — `EventFinder::joinable()` ne rend que `open`
        // et `running` — mais la règle ne doit pas reposer là-dessus.
        $game = $this->game('Ricochets de bouchon');

        // Posé en SQL : `Event` n'a pas de `finish()`, et le desk n'a pas de
        // bouton « clore la partie » — un évènement `finished` sortirait de
        // `EventFinder::joinable()` et rendrait tous les écrans introuvables.
        // L'état existe pourtant au schéma, donc la garde doit le couvrir.
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->getConnection()->executeStatement(
            'UPDATE core_event SET status = :status WHERE id = :id',
            ['status' => EventStatus::Finished->value, 'id' => $this->event->getId()->toRfc4122()],
        );
        $entityManager->clear();
        $game = $this->reread($game);

        try {
            self::getContainer()->get(ApproveGame::class)($game);
            self::fail('Une partie finie devait refuser.');
        } catch (GameRefused $refusal) {
            self::assertStringContainsString('Une partie terminée', $refusal->getMessage());
        }

        self::assertSame(0, $this->rewards());
    }

    #[TestDox('Un nom tenu par un jeu ni retenu ni retiré renvoie à un autre nom')]
    public function testANameHeldByAGameNeitherApprovedNorRetiredAsksForAnotherName(): void
    {
        // Un jeu resté `proposed` : le desk ne peut plus en produire — il
        // n'écrit qu'en un seul `flush`, déjà approuvé — mais la commande
        // console en a laissé avant que sa garde ne remonte, et
        // `Game::reject()` existe. Le nom est pris, et ni le catalogue ni la
        // liste des retirés ne le montrent : on ne peut donc y renvoyer.
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new Game(
            $this->event,
            'Ricochets de bouchon',
            'Des bouchons.',
            'On lance.',
            'Le plus loin.',
            GameFormat::Duel,
            6,
        ));
        $entityManager->flush();

        try {
            self::getContainer()->get(AddGame::class)($this->event, $this->draft());
            self::fail('Un nom déjà tenu devait être refusé.');
        } catch (GameRefused $refusal) {
            self::assertStringContainsString('sans être au catalogue', $refusal->getMessage());
            self::assertStringContainsString('donne-lui un autre nom', $refusal->getMessage());
        }
    }

    #[TestDox("Un parrain qui n'est plus dans la partie est refusé")]
    public function testASponsorNoLongerInTheEventIsRefused(): void
    {
        $this->expectException(GameRefused::class);
        $this->expectExceptionMessage('plus dans la partie');

        self::getContainer()->get(AddGame::class)(
            $this->event,
            ['sponsor' => '0192bc7a-7fff-7000-8000-000000000000'] + $this->draft(),
        );
    }

    /** Ce que la prime de validation a versé en tout, tous parrains confondus. */
    private function rewards(): int
    {
        $paid = 0;

        /** @var list<LedgerEntry> $entries */
        $entries = self::getContainer()->get(LedgerEntryRepository::class)
            ->findBy(['kind' => LedgerKind::GameApproved]);

        foreach ($entries as $entry) {
            $paid += $entry->getAmount();
        }

        return $paid;
    }

    /** Le même jeu, relu après que le gestionnaire a été vidé. */
    private function reread(Game $game): Game
    {
        $fresh = self::getContainer()->get(EntityManagerInterface::class)->find(Game::class, $game->getId());
        self::assertInstanceOf(Game::class, $fresh);

        return $fresh;
    }

    /**
     * Une saisie qui passe, dont chaque test ne change que ce qu'il vérifie.
     *
     * @return array{name: string, material: string, rules: string, win: string, format: string, duration: string, sponsor: string}
     */
    private function draft(): array
    {
        return [
            'name' => 'Ricochets de bouchon',
            'material' => 'Des bouchons et une planche.',
            'rules' => 'Chacun lance trois bouchons.',
            'win' => 'Le plus près du bord.',
            'format' => 'duel',
            'duration' => '6',
            'sponsor' => '',
        ];
    }

    /** Un jeu au catalogue, posé par le chemin du desk. */
    private function game(string $name): Game
    {
        $game = self::getContainer()->get(AddGame::class)($this->event, ['name' => $name] + $this->draft());
        self::assertSame(GameStatus::Approved, $game->getStatus());

        return $game;
    }

    private function starts(): void
    {
        self::getContainer()->get(ChangePhase::class)->start($this->event);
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
