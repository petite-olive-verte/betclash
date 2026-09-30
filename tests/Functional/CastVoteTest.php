<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Service\ChangePhase;
use App\Module\Games\Domain\Exception\VoteRefused;
use App\Module\Games\Domain\GameFormat;
use App\Module\Games\Entity\Game;
use App\Module\Games\Repository\GameRepository;
use App\Module\Games\Service\BallotBox;
use App\Module\Games\Service\CastVote;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Déposer un bulletin (MVP-23, doc/03-flow-partie.md §7).
 *
 * Le barème et le départage se vérifient sans base
 * (`tests/Unit/Module/Games/Domain/`) ; ce qu'on regarde ici est ce qui tient
 * à la partie en cours : qui a le droit de voter, pour quels jeux, et
 * jusqu'à quand.
 */
final class CastVoteTest extends KernelTestCase
{
    private Event $event;

    /** @var array<string, Participant> */
    private array $players = [];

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

        // Une partie ne se lance pas à un seul joueur.
        $this->player('Alice');
        $this->player('Bob');
    }

    #[TestDox('Un bulletin déposé se relit, du premier au troisième')]
    public function testACastBallotIsReadBackFromFirstToThird(): void
    {
        $alice = $this->player('Alice');
        $this->reachesTheVotePhase();

        $this->votes($alice, ['Mölkky', 'Palet breton', 'Curling de table']);

        self::assertSame(
            ['Mölkky', 'Palet breton', 'Curling de table'],
            $this->ballotOf($alice),
        );
    }

    #[TestDox('Refaire son bulletin remplace le précédent, il ne s\'y ajoute pas')]
    public function testCastingTheBallotAgainReplacesThePreviousOne(): void
    {
        $alice = $this->player('Alice');
        $this->reachesTheVotePhase();

        $this->votes($alice, ['Mölkky', 'Palet breton', 'Curling de table']);
        $this->votes($alice, ['Palet breton', 'Mölkky']);

        self::assertSame(['Palet breton', 'Mölkky'], $this->ballotOf($alice));
    }

    #[TestDox('On ne vote pas pour son propre jeu')]
    public function testOneDoesNotVoteForOnesOwnGame(): void
    {
        $alice = $this->player('Alice');
        $this->sponsors($alice, 'Ricochets de bouchon');
        $this->reachesTheVotePhase();

        $this->expectException(VoteRefused::class);

        $this->votes($alice, ['Ricochets de bouchon']);
    }

    #[TestDox('Le jeu d\'un autre parrain, lui, est votable')]
    public function testAnotherSponsorsGameIsVotable(): void
    {
        $alice = $this->player('Alice');
        $this->sponsors($this->player('Bob'), 'Ricochets de bouchon');
        $this->reachesTheVotePhase();

        $this->votes($alice, ['Ricochets de bouchon']);

        self::assertSame(['Ricochets de bouchon'], $this->ballotOf($alice));
    }

    #[TestDox('Le scrutin unique du dimanche soir porte sur tout le catalogue, jeux 1v1 et d\'équipe ensemble')]
    public function testTheSingleBallotCoversOneVersusOneAndTeamGamesAlike(): void
    {
        $alice = $this->player('Alice');
        // Un seul vote au programme, sur tout le catalogue : chaque joueur
        // n'amène qu'un jeu (décision de l'organisateur du 30 septembre 2026).
        $this->reachesTheVotePhase();

        $this->votes($alice, ['Puissance 4 géant', OlympiadeFixtures::teamTwinName('Mölkky')]);

        self::assertSame(['Puissance 4 géant', 'Mölkky en équipe'], $this->ballotOf($alice));
    }

    #[TestDox('Un jeu qui n\'est pas au catalogue n\'est pas au vote')]
    public function testAGameThatIsNotInTheCatalogueIsNotUpForVote(): void
    {
        $alice = $this->player('Alice');
        $proposed = $this->proposes($this->player('Bob'), 'Ricochets de bouchon');
        $this->reachesTheVotePhase();

        self::assertNotContains($proposed->getName(), \array_map(
            static fn (Game $game): string => $game->getName(),
            self::getContainer()->get(BallotBox::class)->votableGames($this->votePhase()),
        ));

        $this->expectException(VoteRefused::class);

        $this->votes($alice, ['Ricochets de bouchon']);
    }

    #[TestDox('Hors phase de vote, aucun bulletin ne passe')]
    public function testOutsideAVotePhaseNoBallotGoesThrough(): void
    {
        $alice = $this->player('Alice');
        self::getContainer()->get(ChangePhase::class)->start($this->event);

        $phase = $this->event->getActivePhase();
        self::assertInstanceOf(Phase::class, $phase);
        self::assertSame(PhaseKind::Duels, $phase->getKind());

        $this->expectException(VoteRefused::class);

        self::getContainer()->get(CastVote::class)($phase, $alice, [$this->gameId('Mölkky')]);
    }

    #[TestDox('Le scrutin clos ne reçoit plus rien')]
    public function testAClosedBallotBoxReceivesNothingMore(): void
    {
        $alice = $this->player('Alice');
        $this->reachesTheVotePhase();
        $phase = $this->votePhase();
        self::getContainer()->get(ChangePhase::class)->next($this->event);

        $this->expectException(VoteRefused::class);

        self::getContainer()->get(CastVote::class)($phase, $alice, [$this->gameId('Mölkky')]);
    }

    #[TestDox('Un participant qui n\'est plus dans la partie ne vote plus')]
    public function testAParticipantWhoIsNoLongerInTheGameDoesNotVoteAnymore(): void
    {
        $alice = $this->player('Alice');
        $alice->withdraw();
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->reachesTheVotePhase();

        $this->expectException(VoteRefused::class);

        $this->votes($alice, ['Mölkky']);
    }

    #[TestDox('Le bulletin déjà déposé survit au forfait de son votant')]
    public function testTheBallotAlreadyCastSurvivesItsVotersWithdrawal(): void
    {
        $alice = $this->player('Alice');
        $this->reachesTheVotePhase();
        $this->votes($alice, ['Mölkky']);

        $alice->withdraw();
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        self::assertSame(['Mölkky'], $this->ballotOf($alice));
    }

    /**
     * @param list<string> $names
     */
    private function votes(Participant $voter, array $names): void
    {
        self::getContainer()->get(CastVote::class)(
            $this->votePhase(),
            $voter,
            \array_map($this->gameId(...), $names),
        );
    }

    /**
     * @return list<string> les noms des jeux du bulletin, du premier au dernier
     */
    private function ballotOf(Participant $voter): array
    {
        return \array_map(
            static fn (Game $game): string => $game->getName(),
            self::getContainer()->get(BallotBox::class)->ballotOf($this->votePhase(), $voter),
        );
    }

    private function gameId(string $name): string
    {
        return $this->game($name)->getId()->toRfc4122();
    }

    private function game(string $name): Game
    {
        foreach (self::getContainer()->get(GameRepository::class)->findBy(['event' => $this->event]) as $game) {
            if ($game->getName() === $name) {
                return $game;
            }
        }

        self::fail(\sprintf('Le jeu « %s » n\'est pas au catalogue.', $name));
    }

    /** Un jeu proposé par un participant, et validé : son parrain existe. */
    private function sponsors(Participant $sponsor, string $name): Game
    {
        $game = $this->proposes($sponsor, $name);
        $game->approve();
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        return $game;
    }

    private function proposes(Participant $proposer, string $name): Game
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $game = new Game(
            $this->event,
            $name,
            'Un bouchon, un seau.',
            'Trois lancers chacun.',
            'Le plus de ricochets.',
            GameFormat::Duel,
            5,
            $proposer,
        );
        $entityManager->persist($game);
        $entityManager->flush();

        return $game;
    }

    /**
     * Le programme jusqu'au scrutin demandé : le premier est celui du samedi
     * soir (jeux de duel), le second celui du dimanche (jeux d'équipe).
     */
    private function reachesTheVotePhase(int $which = 1): void
    {
        $phases = self::getContainer()->get(ChangePhase::class);

        if (EventStatus::Running !== $this->event->getStatus()) {
            $phases->start($this->event);
        }

        $seen = 0;

        while ($seen < $which) {
            if (PhaseKind::Vote === $this->event->getActivePhase()?->getKind()) {
                ++$seen;

                if ($seen === $which) {
                    return;
                }
            }

            $phases->next($this->event);
        }
    }

    private function votePhase(): Phase
    {
        $phase = $this->event->getActivePhase();
        self::assertInstanceOf(Phase::class, $phase);

        return $phase;
    }

    private function player(string $nickname): Participant
    {
        if (isset($this->players[$nickname])) {
            return $this->players[$nickname];
        }

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $participant = new Participant($this->event, Nickname::fromString($nickname), 'renard', ParticipantRole::Player);
        $entityManager->persist($participant);
        $entityManager->flush();

        return $this->players[$nickname] = $participant;
    }
}
