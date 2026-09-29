<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Duels\Domain\DuelSide;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Event\DuelSettled;
use App\Module\Duels\Event\IndividualRankingUpdated;
use App\Module\Duels\Repository\RankingSnapshotRepository;
use App\Module\Duels\Service\RecordLeg;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Shared\Realtime\Topic;
use App\Tests\Support\SpyBus;
use App\Tests\Support\SpyHub;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Le classement individuel de bout en bout (MVP-15) : un duel se règle, la
 * table de cache est réécrite, et toute la salle reçoit la nouvelle grille.
 *
 * Le calcul lui-même est vérifié sans base
 * (`tests/Unit/Module/Duels/Domain/IndividualRankingTest.php`) ; ce qu'on
 * vérifie ici, c'est le branchement : le bon évènement, la bonne écriture, le
 * bon canal.
 */
final class RankingTest extends KernelTestCase
{
    private Event $event;

    /** @var array<string, Participant> */
    private array $players = [];

    private int $rounds = 0;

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

        foreach (['Alice', 'Bob', 'Chloé', 'David'] as $nickname) {
            $this->players[$nickname] = $this->player($nickname);
        }

        SpyBus::forget();
        SpyHub::forget();
    }

    #[TestDox('Aucun duel réglé, aucune ligne de classement')]
    public function testNoSettledDuelNoRankingLine(): void
    {
        self::assertSame([], $this->snapshot());
    }

    #[TestDox('Un duel réglé réécrit le classement de toute l\'édition')]
    public function testASettledDuelRewritesTheRankingOfTheWholeEdition(): void
    {
        $this->settle('Alice', 'Bob', 3, 1);

        // Les quatre joueurs sont classés, pas seulement les deux qui ont joué :
        // le tableau du samedi montre la salle entière dès le premier duel.
        $snapshot = $this->snapshot();

        self::assertSame(['Alice', 'Bob', 'Chloé', 'David'], \array_keys($snapshot));
        self::assertSame([1, 2, 3, 3], \array_column($snapshot, 'rank'));

        // Barème de l'édition : 3–1 vaut 3 points au vainqueur, 1 au vaincu.
        self::assertSame(3, $snapshot['Alice']['points']);
        self::assertSame([1, 0], [$snapshot['Alice']['wins'], $snapshot['Alice']['losses']]);
        self::assertSame([3, 1], [$snapshot['Alice']['legs_for'], $snapshot['Alice']['legs_against']]);
        self::assertSame(1, $snapshot['Alice']['buchholz']);

        self::assertSame(1, $snapshot['Bob']['points']);
        self::assertSame(3, $snapshot['Bob']['buchholz']);
        self::assertSame(0, $snapshot['Chloé']['points']);
    }

    #[TestDox('Un second duel remet les rangs dans l\'ordre')]
    public function testASecondDuelPutsTheRanksBackInOrder(): void
    {
        $this->settle('Alice', 'Bob', 3, 1);
        $this->settle('Chloé', 'David', 3, 0);

        // Chloé passe devant Alice : un 3–0 vaut 4 points, un 3–1 en vaut 3.
        $snapshot = $this->snapshot();

        self::assertSame(1, $snapshot['Chloé']['rank']);
        self::assertSame(2, $snapshot['Alice']['rank']);
        self::assertSame(4, $snapshot['Chloé']['points']);

        // Une ligne par joueur, jamais deux : le cache est réécrit, pas empilé.
        self::assertCount(4, $snapshot);
    }

    #[TestDox('Le verdict rejoué ne duplique pas le classement')]
    public function testTheReplayedVerdictDoesNotDuplicateTheRanking(): void
    {
        $duel = $this->settle('Alice', 'Bob', 3, 0);

        $verdicts = SpyBus::of(DuelSettled::class);
        self::assertCount(1, $verdicts);
        self::getContainer()->get(MessageBusInterface::class)->dispatch($verdicts[0]);

        $snapshot = $this->snapshot();

        self::assertCount(4, $snapshot);
        self::assertSame(4, $snapshot['Alice']['points']);
        self::assertNotNull($duel->getSettledAt());
    }

    #[TestDox('Un joueur forfait garde sa ligne et ses points')]
    public function testAWithdrawnPlayerKeepsTheirLineAndTheirPoints(): void
    {
        $this->settle('Alice', 'Bob', 3, 0);

        // Le forfait sort de l'appariement, pas du week-end : ses duels ont eu
        // lieu (`Participant::withdraw()`).
        $this->players['Alice']->withdraw();
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $this->settle('Chloé', 'David', 3, 1);

        $snapshot = $this->snapshot();

        self::assertCount(4, $snapshot);
        self::assertSame(4, $snapshot['Alice']['points']);
        // Son rang est recalculé avec les autres, pas laissé au tour d'avant.
        self::assertSame(1, $snapshot['Alice']['rank']);
        self::assertSame(2, $snapshot['Chloé']['rank']);
    }

    #[TestDox('Le classement mis à jour part sur le canal ranking')]
    public function testTheUpdatedRankingGoesOutOnTheRankingChannel(): void
    {
        $this->settle('Alice', 'Bob', 3, 0);

        self::assertCount(1, SpyBus::of(IndividualRankingUpdated::class));

        $updates = SpyHub::on(Topic::ranking($this->event->getId()));

        self::assertCount(1, $updates);
        self::assertFalse($updates[0]->isPrivate());
        self::assertStringContainsString('ranking-individual', $updates[0]->getData());
        self::assertStringContainsString('Alice', $updates[0]->getData());
    }

    #[TestDox('Un duel joker réglé ne compte que pour le joueur qui l\'affronte')]
    public function testASettledJokerDuelOnlyCountsForThePlayerFacingIt(): void
    {
        // Alice, que l'effectif impair laisse seule, affronte Bob qui tient le
        // joker. Alice gagne 3–1 (#135).
        $this->settleJoker('Alice', 'Bob', 3, 1);

        $snapshot = $this->snapshot();

        // Pour Alice, le duel compte comme un autre : ses points, sa victoire,
        // ses manches. Bob entre à son Buchholz, avec ses 0 point.
        self::assertSame(3, $snapshot['Alice']['points']);
        self::assertSame([1, 0], [$snapshot['Alice']['wins'], $snapshot['Alice']['losses']]);
        self::assertSame([3, 1], [$snapshot['Alice']['legs_for'], $snapshot['Alice']['legs_against']]);
        self::assertSame(0, $snapshot['Alice']['buchholz']);

        // Bob tenait le joker : ni point, ni défaite, ni manche, et Alice
        // n'entre pas à son Buchholz — ce duel ne compte pas pour lui.
        self::assertSame(0, $snapshot['Bob']['points']);
        self::assertSame([0, 0], [$snapshot['Bob']['wins'], $snapshot['Bob']['losses']]);
        self::assertSame([0, 0], [$snapshot['Bob']['legs_for'], $snapshot['Bob']['legs_against']]);
        self::assertSame(0, $snapshot['Bob']['buchholz']);
    }

    /**
     * Le duel joker joué jusqu'à son verdict : `$joker` est celui des deux qui
     * le tient, et il n'en tire rien (#135).
     */
    private function settleJoker(string $winner, string $joker, int $winnerLegs, int $loserLegs): Duel
    {
        return $this->settle($winner, $joker, $winnerLegs, $loserLegs, $joker);
    }

    /**
     * Le duel joué jusqu'à son verdict, manche par manche : c'est le seul
     * chemin par lequel un duel se règle vraiment, donc le seul qui prouve le
     * branchement.
     */
    private function settle(string $winner, string $loser, int $winnerLegs, int $loserLegs, ?string $joker = null): Duel
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        // Un tour par duel, donc un jeu par duel : un tour = un jeu (#99), et
        // la base le tient (`uniq_duel_round_jeu`).
        $catalogue = self::getContainer()->get(CatalogueReaderInterface::class)->forDuels($this->event);
        $game = $catalogue[$this->rounds % \count($catalogue)];

        $jokerSide = match ($joker) {
            null => null,
            $winner => DuelSide::A,
            default => DuelSide::B,
        };

        $duel = Duel::announce($this->round($game->id), $this->players[$winner], $this->players[$loser], $game->id, 1, 3, [], $jokerSide);
        $entityManager->persist($duel);
        $entityManager->flush();

        $recordLeg = self::getContainer()->get(RecordLeg::class);

        for ($leg = 0; $leg < $loserLegs; ++$leg) {
            $recordLeg($duel, $this->players[$loser]);
        }

        for ($leg = 0; $leg < $winnerLegs; ++$leg) {
            $recordLeg($duel, $this->players[$winner]);
        }

        return $duel;
    }

    /** Un tour par duel : chacun se clôt sur son propre verdict, sur son jeu. */
    private function round(Uuid $gameId): Round
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $phase = $this->event->getPhases()[0];
        self::assertNotNull($phase);

        $round = Round::published($this->event, $phase, ++$this->rounds, $gameId);
        $entityManager->persist($round);
        $entityManager->flush();

        return $round;
    }

    /**
     * Le cache de lecture tel qu'il est en base, indexé par pseudo.
     *
     * @return array<string, array{rank: int, points: int, wins: int, losses: int, legs_for: int, legs_against: int, buchholz: int}>
     */
    private function snapshot(): array
    {
        $rows = [];

        foreach (self::getContainer()->get(RankingSnapshotRepository::class)->individual($this->event) as $snapshot) {
            $rows[$snapshot->getParticipant()->getNickname()] = [
                'rank' => $snapshot->getRank(),
                'points' => $snapshot->getPoints(),
                'wins' => $snapshot->getWins(),
                'losses' => $snapshot->getLosses(),
                'legs_for' => $snapshot->getLegsFor(),
                'legs_against' => $snapshot->getLegsAgainst(),
                'buchholz' => $snapshot->getBuchholz(),
            ];
        }

        return $rows;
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
