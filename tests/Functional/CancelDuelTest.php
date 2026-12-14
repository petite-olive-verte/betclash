<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\MarketStatus;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Betting\Service\PlaceBet;
use App\Module\Betting\Service\Wallet;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Event\ParticipantJoined;
use App\Module\Duels\Domain\DuelStatus;
use App\Module\Duels\Domain\Exception\InvalidDuel;
use App\Module\Duels\Domain\RoundStatus;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Event\DuelAnnounced;
use App\Module\Duels\Event\DuelCancelled;
use App\Module\Duels\Service\CancelDuel;
use App\Module\Duels\Service\RecordLeg;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Tests\Support\SpyBus;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * L'annulation d'un duel par le commissaire (MVP-19,
 * doc/03-flow-partie.md §3.1) : le motif est obligatoire et public, les mises
 * repartent entières, et le tour ne reste pas coincé derrière.
 *
 * On observe les jetons par la cagnotte du parieur, jamais en relisant le
 * livre : c'est ce que le joueur voit sur son téléphone.
 */
final class CancelDuelTest extends KernelTestCase
{
    use StartsTheGame;

    private Event $event;

    private Participant $alice;

    private Participant $bob;

    private Participant $chloe;

    private Duel $duel;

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
        $this->alice = $this->player('Alice');
        $this->bob = $this->player('Bob');
        $this->chloe = $this->player('Chloé');

        // La salle est au complet : le commissaire lance la partie, sans quoi
        // il n'y a ni duel ni marché (MVP-19b, #96).
        self::startTheGame($this->event);

        $this->duel = $this->announce();

        SpyBus::forget();
    }

    #[TestDox('Un duel annoncé s\'annule, avec son motif')]
    public function testAnAnnouncedDuelIsCancelledWithItsReason(): void
    {
        $this->cancels('Match arrangé — pacte de partage constaté.');

        self::assertSame(DuelStatus::Cancelled, $this->duel->getStatus());
        self::assertSame('Match arrangé — pacte de partage constaté.', $this->duel->getCancelReason());
        self::assertNotNull($this->duel->getCancelledAt());
    }

    #[TestDox('Un duel en cours s\'annule aussi, sans vainqueur ni points')]
    public function testARunningDuelIsAlsoCancelledWithoutWinnerOrPoints(): void
    {
        self::getContainer()->get(RecordLeg::class)($this->duel, $this->alice, $this->alice);

        $this->cancels('Blessure de Bob.');

        self::assertSame(DuelStatus::Cancelled, $this->duel->getStatus());
        self::assertNull($this->duel->getWinner());
        self::assertSame([0, 0], [$this->duel->getPointsA(), $this->duel->getPointsB()]);
    }

    #[TestDox('Un motif vide est refusé : aucune annulation ne reste inexpliquée')]
    public function testAnEmptyReasonIsRefused(): void
    {
        $this->expectException(InvalidDuel::class);
        $this->expectExceptionMessage('motif');

        $this->cancels('   ');
    }

    #[TestDox('Un duel réglé ne s\'annule pas depuis le desk')]
    public function testASettledDuelIsNotCancelledFromTheDesk(): void
    {
        // Trois manches : le format de l'édition (#134). En deux, ce duel se
        // réglerait sous un barème que la configuration ne connaît plus, et
        // figerait 0 point en silence — le cas même que ce ticket écarte.
        $recordLeg = self::getContainer()->get(RecordLeg::class);
        $recordLeg($this->duel, $this->alice, $this->alice);
        $recordLeg($this->duel, $this->alice, $this->alice);
        $recordLeg($this->duel, $this->alice, $this->alice);

        self::assertSame(DuelStatus::Settled, $this->duel->getStatus());

        $this->expectException(InvalidDuel::class);
        // Le message dit où aller : la manœuvre existe, mais en console.
        $this->expectExceptionMessage('console');

        $this->cancels('Match arrangé découvert après coup.');
    }

    #[TestDox('Les mises reviennent entières au parieur')]
    public function testTheStakesComeBackWholeToTheBettor(): void
    {
        $before = $this->balance($this->chloe);
        $this->bets($this->chloe, 'Alice', 20);

        self::assertSame($before - 20, $this->balance($this->chloe));

        $this->cancels('Manette cassée.');

        self::assertSame($before, $this->balance($this->chloe));
        self::assertSame(MarketStatus::Voided, $this->market()->getStatus());
        self::assertCount(1, self::getContainer()
            ->get(\App\Module\Betting\Repository\LedgerEntryRepository::class)
            ->findBy(['kind' => LedgerKind::BetRefund]));
    }

    #[TestDox('Annuler le dernier duel d\'un tour clôture le tour')]
    public function testCancellingTheLastDuelOfARoundClosesTheRound(): void
    {
        $this->cancels('Plus personne pour jouer.');

        self::assertSame(RoundStatus::Closed, $this->duel->getRound()->getStatus());
    }

    #[TestDox('L\'annonce porte le motif et le choix de rejouer')]
    public function testTheAnnouncementCarriesTheReasonAndTheReplayChoice(): void
    {
        $this->cancels('Terrain inondé.', replay: true);

        $announcements = SpyBus::of(DuelCancelled::class);

        self::assertCount(1, $announcements);
        self::assertTrue($announcements[0]->duelId->equals($this->duel->getId()));
        self::assertSame('Terrain inondé.', $announcements[0]->reason);
        self::assertTrue($announcements[0]->replay);
        self::assertTrue($this->duel->isReplayed());
    }

    #[TestDox('Un duel annulé sans rejeu le dit')]
    public function testACancelledDuelWithoutReplaySaysSo(): void
    {
        $this->cancels('Les deux joueurs abandonnent.');

        self::assertFalse($this->duel->isReplayed());
    }

    private function cancels(string $reason, bool $replay = false): void
    {
        self::getContainer()->get(CancelDuel::class)($this->duel, $reason, $replay);
    }

    private function bets(Participant $bettor, string $camp, int $amount): void
    {
        foreach ($this->market()->getOutcomes() as $outcome) {
            if ($outcome->getLabel() === $camp) {
                self::getContainer()->get(PlaceBet::class)($bettor, $outcome, $amount);

                return;
            }
        }

        self::fail(\sprintf('Le marché n\'a pas de camp « %s ».', $camp));
    }

    private function market(): Market
    {
        $market = self::getContainer()->get(MarketRepository::class)
            ->findOneBySubject(SubjectType::Duel, $this->duel->getId(), MarketKind::Winner);

        self::assertInstanceOf(Market::class, $market);

        return $market;
    }

    private function balance(Participant $participant): int
    {
        return self::getContainer()->get(Wallet::class)->balance($participant);
    }

    private function announce(): Duel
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

        return $duel;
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
