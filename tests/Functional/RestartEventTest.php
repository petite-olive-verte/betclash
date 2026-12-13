<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\ChristmasFixtures;
use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Domain\IdempotencyKey;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Service\Ledger;
use App\Module\Betting\Service\Wallet;
use App\Module\Core\Domain\EventMode;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\Exception\InvalidRestart;
use App\Module\Core\Domain\MasterView;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Domain\ParticipantStatus;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Domain\StaffPassword;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Repository\SessionRepository;
use App\Module\Core\Service\JoinEvent;
use App\Module\Core\Service\RestartEvent;
use App\Module\Core\Service\WithdrawParticipant;
use App\Module\Games\Contract\ScoringMode;
use App\Module\Games\Entity\Game;
use App\Module\Games\Repository\GameRepository;
use App\Module\Games\Service\AddGame;
use App\Module\Games\Service\RetireGame;
use App\Module\Organizer\Service\StaffTeam;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * La relance de la partie (#147).
 *
 * Ce qu'on regarde n'est pas la forme du geste, c'est ce que la salle
 * retrouve : le même code de partie, les mêmes joueurs sous les mêmes pseudos,
 * leurs téléphones toujours reliés à quelqu'un, un mur au lobby — et plus rien
 * de la partie d'avant.
 */
final class RestartEventTest extends KernelTestCase
{
    use StartsTheGame;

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
        $this->joins('Alice');
        $this->joins('Bob', avatar: 'crabe');
    }

    #[TestDox('La partie relancée reprend le code de partie, et l\'ancienne en reçoit un autre')]
    public function testTheRestartTakesOverTheJoinCode(): void
    {
        $code = $this->event->getJoinCode()->value;

        $restart = $this->restart();

        self::assertSame($code, $restart->getJoinCode()->value);
        self::assertNotSame($code, $this->event->getJoinCode()->value);
        self::assertSame(EventStatus::Archived, $this->event->getStatus());
    }

    #[TestDox('Le slug canonique reste sur la partie vivante, l\'archive est suffixée par son rang')]
    public function testTheCanonicalSlugStaysOnTheLiveEvent(): void
    {
        $slug = $this->event->getSlug();

        $first = $this->restart();

        self::assertSame($slug, $first->getSlug());
        self::assertSame($slug.'-r1', $this->event->getSlug());

        $second = $this->restart($first);

        self::assertSame($slug, $second->getSlug());
        self::assertSame($slug.'-r2', $first->getSlug());
    }

    #[TestDox('Un slug déjà au maximum est tronqué pour faire place à son rang')]
    public function testASlugAlreadyAtItsMaximumIsTruncatedToMakeRoomForItsRank(): void
    {
        // La colonne fait 80 caractères : suffixer un slug déjà plein le ferait
        // déborder, et Postgres refuserait la relance en pleine salle.
        $long = \str_pad('olympiade-', Event::SLUG_MAX_LENGTH, 'x');
        $this->rename($this->event, $long);

        $restart = $this->restart();

        self::assertSame($long, $restart->getSlug());
        self::assertSame(Event::SLUG_MAX_LENGTH, \mb_strlen($this->event->getSlug()));
        self::assertStringEndsWith('-r1', $this->event->getSlug());
    }

    #[TestDox('La partie relancée est ouverte, le mur au lobby, et elle nomme celle qu\'elle remplace')]
    public function testTheRestartIsOpenOnTheLobbyAndNamesItsPredecessor(): void
    {
        $restart = $this->restart();

        self::assertSame(EventStatus::Open, $restart->getStatus());
        self::assertTrue($restart->projects(MasterView::Lobby));
        self::assertSame($this->event->getId()->toRfc4122(), $restart->getRestartedFrom()?->getId()->toRfc4122());
    }

    #[TestDox('Une soirée de Noël relancée reste une soirée de Noël, et une Olympiade une Olympiade')]
    public function testTheRestartKeepsTheMode(): void
    {
        $christmas = self::getContainer()->get(ChristmasFixtures::class)->load('noel-relance', 'Noël relancé', 1)['event'];

        self::assertSame(EventMode::ChristmasLyve, $this->restart($christmas)->getMode());
        self::assertSame(EventMode::Olympiade, $this->restart()->getMode());
    }

    #[TestDox('La partie relancée garde le mot de passe commissaire de l\'organisateur')]
    public function testTheRestartKeepsTheStaffPassword(): void
    {
        $this->get(StaffTeam::class)->changePassword($this->event, StaffPassword::fromString('tournoi-du-lac'));

        $restart = $this->restart();

        self::assertSame('tournoi-du-lac', $restart->getStaffPassword());
    }

    #[TestDox('Le programme est recopié phase par phase, toutes en attente')]
    public function testTheProgrammeIsCopiedPhaseByPhase(): void
    {
        $expected = [];

        foreach ($this->event->getPhases() as $phase) {
            $expected[] = $this->shapeOf($phase);
        }

        // Les réglages voyagent avec la phase : le scrutin y porte sa portée, et
        // le dimanche la taille d'équipe choisie au desk. Les perdre rendrait un
        // programme qui a l'air juste et qui ne l'est pas.
        self::assertNotSame([[]], \array_unique(\array_column($expected, 4), \SORT_REGULAR));

        $restart = $this->restart();
        $copied = [];

        foreach ($restart->getPhases() as $phase) {
            $copied[] = $this->shapeOf($phase);
            self::assertFalse($phase->isActive());
        }

        self::assertSame($expected, $copied);
        self::assertNull($restart->getActivePhase());
    }

    #[TestDox('Les joueurs repartent avec leur pseudo, leur avatar et leur camp')]
    public function testThePlayersComeBackWithTheirNicknameAvatarAndRole(): void
    {
        $this->joins('Public', ParticipantRole::Spectator, 'tortue');

        $restart = $this->restart();
        $roster = [];

        foreach ($restart->getParticipants() as $participant) {
            $roster[$participant->getNickname()] = [$participant->getAvatar(), $participant->getRole()];
        }

        self::assertSame([
            'Alice' => ['hibou', ParticipantRole::Player],
            'Bob' => ['crabe', ParticipantRole::Player],
            'Public' => ['tortue', ParticipantRole::Spectator],
        ], $roster);
    }

    #[TestDox('Un joueur qui avait déclaré forfait rejoue dans la partie relancée')]
    public function testAWithdrawnPlayerPlaysAgainInTheRestart(): void
    {
        self::startTheGame($this->event);
        ($this->get(WithdrawParticipant::class))($this->participant('Alice'));

        $restart = $this->restart();

        foreach ($restart->getParticipants() as $participant) {
            self::assertSame(
                ParticipantStatus::Active,
                $participant->getStatus(),
                $participant->getNickname().' devrait rejouer',
            );
        }
    }

    #[TestDox('Le téléphone de chaque joueur suit : sa session pointe son homologue')]
    public function testEachPhoneFollowsToItsCounterpart(): void
    {
        $sessions = $this->sessionsByNickname();
        self::assertSame(['Alice' => 1, 'Bob' => 1], $sessions);

        $restart = $this->restart();

        self::assertSame(['Alice' => 1, 'Bob' => 1], $this->sessionsByNickname());

        foreach ($this->get(SessionRepository::class)->findAll() as $session) {
            self::assertSame(
                $restart->getId()->toRfc4122(),
                $session->getParticipant()->getEvent()->getId()->toRfc4122(),
                'aucune session ne doit rester sur la partie archivée',
            );
        }
    }

    #[TestDox('Le lien de reprise en vol ne suit pas : il meurt avec la partie d\'avant')]
    public function testTheRecoveryTokenInFlightDoesNotFollow(): void
    {
        $nonce = $this->participant('Alice')->openRecovery();
        $this->get(EntityManagerInterface::class)->flush();

        $restart = $this->restart();

        foreach ($restart->getParticipants() as $participant) {
            self::assertFalse($participant->awaitsRecovery($nonce), 'aucun jeton de reprise ne doit suivre');
        }
    }

    #[TestDox('Une partie archivée ne se relance plus, et le refus ne casse rien')]
    public function testAnArchivedEventIsNotRestartedAgainAndTheRefusalBreaksNothing(): void
    {
        $restart = $this->restart();
        $archived = $this->event;

        try {
            ($this->get(RestartEvent::class))($archived);
            self::fail('Une partie archivée s\'est relancée.');
        } catch (InvalidRestart) {
            // C'est le refus attendu. Ce qui suit est le vrai sujet.
        }

        // Le refus doit tomber **avant** la transaction : `wrapInTransaction`
        // ferme l'EntityManager quand une exception en remonte, et le desk, qui
        // rattrape ce refus pour en faire un 422, relit ensuite la partie pour
        // rendre sa page. Un gestionnaire fermé lui rendrait un 500.
        self::assertTrue($this->get(EntityManagerInterface::class)->isOpen());
        self::assertSame(100, $this->balanceOf($restart, 'Alice'));
    }

    #[TestDox('Chaque joueur repart avec la cagnotte de départ')]
    public function testEveryPlayerComesBackWithTheStartingPurse(): void
    {
        self::startTheGame($this->event);
        $this->get(Ledger::class)->append(new LedgerEntry(
            $this->event,
            $this->participant('Alice'),
            -30,
            LedgerKind::BetStake,
            IdempotencyKey::fromString('stake:test:alice'),
            'une mise de la partie d\'avant',
        ));

        self::assertSame(70, $this->balanceOf($this->event, 'Alice'));

        $restart = $this->restart();

        self::assertSame(100, $this->balanceOf($restart, 'Alice'));
        self::assertSame(100, $this->balanceOf($restart, 'Bob'));
    }

    #[TestDox('Le catalogue retenu est recopié, et le parrain touche sa prime de nouveau')]
    public function testTheApprovedCatalogueIsCopiedAndTheSponsorIsPaidAgain(): void
    {
        $this->proposes('Alice', 'Lancer de chaussette');

        self::assertSame(110, $this->balanceOf($this->event, 'Alice'));

        $restart = $this->restart();

        self::assertContains('Lancer de chaussette', $this->catalogueOf($restart));
        self::assertCount(
            OlympiadeFixtures::catalogueSize() + 1,
            $this->catalogueOf($restart),
            'le catalogue de la partie neuve doit porter les mêmes jeux',
        );
        self::assertSame(110, $this->balanceOf($restart, 'Alice'), 'la prime du parrain repart');
        self::assertSame(100, $this->balanceOf($restart, 'Bob'));
    }

    #[TestDox('Un jeu relancé garde son mode de score et ses paris')]
    public function testARestartedGameKeepsItsScoringAndBets(): void
    {
        ($this->get(AddGame::class))($this->event, [
            'name' => 'Bataille des ballons',
            'material' => 'Un ballon par joueur, une ficelle.',
            'rules' => 'Chacun garde son ballon à la cheville.',
            'win' => 'Le dernier ballon intact fait gagner son équipe.',
            'format' => 'team',
            'duration' => '10',
            'sponsor' => '',
            'scoring' => 'last_standing',
        ]);
        $this->get(EntityManagerInterface::class)->flush();

        $restart = $this->restart();

        $copy = $this->get(GameRepository::class)->named($restart, 'Bataille des ballons');
        self::assertInstanceOf(Game::class, $copy);
        self::assertSame(ScoringMode::LastStanding, $copy->getScoring());
        self::assertFalse($copy->opensBets());
    }

    #[TestDox('Un jeu retiré du catalogue ne revient pas dans la partie relancée')]
    public function testARetiredGameDoesNotComeBack(): void
    {
        $games = $this->get(GameRepository::class);
        $retired = $games->named($this->event, 'Mölkky');
        self::assertInstanceOf(Game::class, $retired);
        ($this->get(RetireGame::class))($retired);

        $restart = $this->restart();

        self::assertNotContains('Mölkky', $this->catalogueOf($restart));
        self::assertSame([], $games->retired($restart));
    }

    /**
     * Ce qui fait une phase, du point de vue de la relance.
     *
     * @return array{int, PhaseKind, string, ?\DateTimeImmutable, array<string, scalar>}
     */
    private function shapeOf(Phase $phase): array
    {
        return [
            $phase->getPosition(),
            $phase->getKind(),
            $phase->getLabel(),
            $phase->getStartsAt(),
            $phase->getSettings(),
        ];
    }

    /** @return list<string> */
    private function catalogueOf(Event $event): array
    {
        return \array_map(
            static fn (Game $game): string => $game->getName(),
            $this->get(GameRepository::class)->catalogue($event),
        );
    }

    private function balanceOf(Event $event, string $nickname): int
    {
        $participant = $this->get(ParticipantRepository::class)
            ->findOneByNickname($event, Nickname::fromString($nickname));

        self::assertInstanceOf(Participant::class, $participant);

        return $this->get(Wallet::class)->balance($participant);
    }

    /** Un joueur apporte un jeu, que le commissaire retient : le parrain est payé. */
    private function proposes(string $nickname, string $name): void
    {
        ($this->get(AddGame::class))($this->event, [
            'name' => $name,
            'material' => 'Une chaussette, une ligne de lancer.',
            'rules' => 'Trois lancers chacun.',
            'win' => 'Le plus loin gagne.',
            'format' => 'duel',
            'duration' => '5',
            'sponsor' => $this->participant($nickname)->getId()->toRfc4122(),
        ]);
    }

    /** Le slug n'a pas de mutateur de domaine : c'est une donnée de mise en place. */
    private function rename(Event $event, string $slug): void
    {
        $entityManager = $this->get(EntityManagerInterface::class);
        $entityManager->getConnection()->executeStatement(
            'UPDATE core_event SET slug = :slug WHERE id = :id',
            ['slug' => $slug, 'id' => $event->getId()->toRfc4122()],
        );
        $entityManager->refresh($event);
    }

    private function restart(?Event $event = null): Event
    {
        return ($this->get(RestartEvent::class))($event ?? $this->event);
    }

    /** @return array<string, int> */
    private function sessionsByNickname(): array
    {
        $counts = [];

        foreach ($this->get(SessionRepository::class)->findAll() as $session) {
            $nickname = $session->getParticipant()->getNickname();
            $counts[$nickname] = ($counts[$nickname] ?? 0) + 1;
        }

        return $counts;
    }

    private function joins(string $nickname, ParticipantRole $role = ParticipantRole::Player, string $avatar = 'hibou'): void
    {
        ($this->get(JoinEvent::class))($this->event, Nickname::fromString($nickname), $avatar, $role);
    }

    private function participant(string $nickname): Participant
    {
        $participant = $this->get(ParticipantRepository::class)
            ->findOneByNickname($this->event, Nickname::fromString($nickname));

        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function get(string $class): object
    {
        $service = self::getContainer()->get($class);
        \assert($service instanceof $class);

        return $service;
    }
}
