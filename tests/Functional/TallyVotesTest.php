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
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Service\ChangePhase;
use App\Module\Games\Domain\GameFormat;
use App\Module\Games\Entity\Game;
use App\Module\Games\Event\BestGameElected;
use App\Module\Games\Repository\GameRepository;
use App\Module\Games\Service\CastVote;
use App\Tests\Support\SpyBus;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Le dépouillement à la clôture du scrutin (MVP-23,
 * doc/03-flow-partie.md §7).
 *
 * Le calcul se vérifie sans base (`VoteTallyTest`) ; ce qu'on regarde ici est
 * la chaîne entière : la phase se ferme, un jeu est élu — et personne n'est
 * payé. Le vote ne rapporte plus de jetons, seulement des points au classement
 * des créateurs (décision de l'organisateur du 30 septembre 2026).
 */
final class TallyVotesTest extends KernelTestCase
{
    private Event $event;

    /** @var array<string, Participant> */
    private array $players = [];

    protected function setUp(): void
    {
        self::bootKernel();
        SpyBus::forget();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        foreach (LedgerGuard::install() as $sql) {
            $entityManager->getConnection()->executeStatement($sql);
        }

        $this->event = self::getContainer()->get(OlympiadeFixtures::class)->load();

        $this->player('Alice');
        $this->player('Bob');
        $this->player('Chloé');
    }

    #[TestDox('La clôture élit le jeu le plus voté')]
    public function testTheClosingElectsTheMostVotedGame(): void
    {
        $this->reachesTheVotePhase();
        $this->votes('Alice', ['Mölkky', 'Palet breton']);
        $this->votes('Bob', ['Mölkky', 'Curling de table']);

        $this->closesTheBallot();

        $elections = SpyBus::of(BestGameElected::class);
        self::assertCount(1, $elections);
        self::assertSame('Mölkky', $elections[0]->gameName);
        self::assertSame(6, $elections[0]->points);
    }

    #[TestDox('Le parrain du jeu élu ne touche aucun jeton : le vote ne rapporte que des points de créateur')]
    public function testTheSponsorOfTheElectedGameGetsNoTokens(): void
    {
        $this->sponsors('Chloé', 'Ricochets de bouchon');
        $this->reachesTheVotePhase();
        $this->votes('Alice', ['Ricochets de bouchon']);
        $this->votes('Bob', ['Ricochets de bouchon']);

        $this->closesTheBallot();

        $elections = SpyBus::of(BestGameElected::class);
        self::assertCount(1, $elections);
        self::assertSame('Ricochets de bouchon', $elections[0]->gameName);
        self::assertSame(0, $this->rewardOf('Chloé'));
        self::assertSame([], self::getContainer()->get(LedgerEntryRepository::class)
            ->findBy(['kind' => LedgerKind::BestGame]));
    }

    #[TestDox("Un jeu de l'organisateur est élu sans que personne ne soit payé")]
    public function testAnOrganiserGameIsElectedWithoutAnybodyBeingPaid(): void
    {
        $this->reachesTheVotePhase();
        $this->votes('Alice', ['Mölkky']);

        $this->closesTheBallot();

        self::assertCount(1, SpyBus::of(BestGameElected::class));
        self::assertSame([], self::getContainer()->get(LedgerEntryRepository::class)
            ->findBy(['kind' => LedgerKind::BestGame]));
    }

    #[TestDox("Une urne vide n'élit personne")]
    public function testAnEmptyBallotBoxElectsNobody(): void
    {
        $this->sponsors('Chloé', 'Ricochets de bouchon');
        $this->reachesTheVotePhase();

        $this->closesTheBallot();

        self::assertSame([], SpyBus::of(BestGameElected::class));
        self::assertSame(0, $this->rewardOf('Chloé'));
    }

    #[TestDox("Fermer une phase qui n'est pas un scrutin ne dépouille rien")]
    public function testClosingAPhaseThatIsNotABallotTalliesNothing(): void
    {
        self::getContainer()->get(ChangePhase::class)->start($this->event);
        self::assertSame(PhaseKind::Duels, $this->votePhase()->getKind());

        self::getContainer()->get(ChangePhase::class)->next($this->event);

        self::assertSame([], SpyBus::of(BestGameElected::class));
    }

    private function rewardOf(string $nickname): int
    {
        $paid = 0;

        /** @var list<LedgerEntry> $entries */
        $entries = self::getContainer()->get(LedgerEntryRepository::class)
            ->findBy(['kind' => LedgerKind::BestGame]);

        foreach ($entries as $entry) {
            if ($entry->getParticipant()?->getNickname() === $nickname) {
                $paid += $entry->getAmount();
            }
        }

        return $paid;
    }

    /**
     * @param list<string> $names
     */
    private function votes(string $nickname, array $names): void
    {
        self::getContainer()->get(CastVote::class)(
            $this->votePhase(),
            $this->player($nickname),
            \array_map($this->gameId(...), $names),
        );
    }

    private function gameId(string $name): string
    {
        foreach (self::getContainer()->get(GameRepository::class)->findBy(['event' => $this->event]) as $game) {
            if ($game->getName() === $name) {
                return $game->getId()->toRfc4122();
            }
        }

        self::fail(\sprintf('Le jeu « %s » n\'est pas au catalogue.', $name));
    }

    /** Un jeu proposé par un participant, et validé : son parrain existe. */
    private function sponsors(string $nickname, string $name, GameFormat $format = GameFormat::Duel): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $game = new Game(
            $this->event,
            $name,
            'Un bouchon, un seau.',
            'Trois lancers chacun.',
            'Le plus de ricochets.',
            $format,
            5,
            $this->player($nickname),
        );
        $game->approve();
        $entityManager->persist($game);
        $entityManager->flush();
    }

    /** Le programme jusqu'au prochain scrutin, où qu'on en soit. */
    private function reachesTheVotePhase(): void
    {
        $phases = self::getContainer()->get(ChangePhase::class);

        if (EventStatus::Running !== $this->event->getStatus()) {
            $phases->start($this->event);
        }

        while (PhaseKind::Vote !== $this->event->getActivePhase()?->getKind()) {
            $phases->next($this->event);
        }
    }

    private function closesTheBallot(): void
    {
        self::getContainer()->get(ChangePhase::class)->next($this->event);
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
