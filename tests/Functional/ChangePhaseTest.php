<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\MarketStatus;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Betting\Service\PlaceBet;
use App\Module\Betting\Service\Wallet;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\Exception\InvalidPhase;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Domain\PhaseStatus;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Event\EventPhaseChanged;
use App\Module\Core\Event\ParticipantJoined;
use App\Module\Core\Service\ChangePhase;
use App\Module\Duels\Domain\DuelStatus;
use App\Module\Duels\Domain\RoundStatus;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Service\GenerateRound;
use App\Module\Duels\Service\PublishRound;
use App\Module\Games\Repository\GameRepository;
use App\Tests\Support\SpyBus;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Le passage de phase, du lancement de la partie à la clôture d'une tranche du
 * programme (MVP-19, doc/03-flow-partie.md §2).
 *
 * Ce qu'on regarde n'est pas le statut d'une ligne, c'est ce que la salle
 * perd : les duels que plus personne ne jouera, et les mises qui reviennent
 * dans les cagnottes.
 */
final class ChangePhaseTest extends KernelTestCase
{
    private Event $event;

    private Participant $alice;

    private Participant $bob;

    private Participant $chloe;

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

        SpyBus::forget();
    }

    #[TestDox('Une partie de moins de trois jeux ne se lance pas : le vote en classe trois')]
    public function testAnEventWithFewerThanThreeGamesDoesNotStart(): void
    {
        $this->keepsOnly(2);

        try {
            $this->starts();
            self::fail('La partie s\'est lancée avec deux jeux.');
        } catch (InvalidPhase $refusal) {
            self::assertStringContainsString('au moins 3', $refusal->getMessage());
            self::assertStringContainsString('lancer la partie', $refusal->getMessage());
        }

        self::assertFalse($this->event->isRunning());
    }

    #[TestDox('Le vote ne s\'ouvre pas si le catalogue est tombé sous trois jeux')]
    public function testTheBallotDoesNotOpenBelowThreeGames(): void
    {
        $this->starts();

        while (PhaseKind::TeamMatches !== $this->event->getActivePhase()?->getKind()) {
            $this->next();
        }

        // Le dimanche, des jeux d'équipe peuvent encore sortir du catalogue.
        $this->keepsOnly(2);

        $this->expectException(InvalidPhase::class);
        $this->expectExceptionMessage('ouvrir le vote');

        $this->next();
    }

    /** Ne garde que ce nombre de jeux au catalogue : les autres sont retirés. */
    private function keepsOnly(int $count): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        foreach (\array_slice(self::getContainer()->get(GameRepository::class)->catalogue($this->event), $count) as $game) {
            $game->retire();
        }

        $entityManager->flush();
    }

    #[TestDox('Lancer la partie active la première phase du programme')]
    public function testStartingTheEventActivatesTheFirstPhaseOfTheProgramme(): void
    {
        $this->starts();

        self::assertSame(EventStatus::Running, $this->event->getStatus());
        self::assertSame(PhaseKind::Duels, $this->event->getActivePhase()?->getKind());
        self::assertSame(PhaseStatus::Active, $this->phaseAt(0)->getStatus());
    }

    #[TestDox('Le lancement annonce la phase qui commence')]
    public function testStartingAnnouncesThePhaseThatBegins(): void
    {
        $this->starts();

        $changes = SpyBus::of(EventPhaseChanged::class);

        self::assertCount(1, $changes);
        self::assertNull($changes[0]->previousPhaseId);
        self::assertTrue($changes[0]->nextPhaseId?->equals($this->phaseAt(0)->getId()));
    }

    #[TestDox('Une partie déjà lancée ne se relance pas')]
    public function testAnAlreadyStartedEventDoesNotStartAgain(): void
    {
        $this->starts();

        $this->expectException(InvalidPhase::class);

        $this->starts();
    }

    #[TestDox('Passer à la phase suivante ferme celle qui était en cours')]
    public function testMovingToTheNextPhaseClosesTheOneInProgress(): void
    {
        $this->starts();

        $this->next();

        self::assertSame(PhaseStatus::Closed, $this->phaseAt(0)->getStatus());
        self::assertSame(PhaseKind::TeamMatches, $this->event->getActivePhase()?->getKind());
    }

    #[TestDox('Fermer la phase annule les duels qu\'on ne jouera plus et rembourse les mises')]
    public function testClosingThePhaseCancelsTheUnplayedDuelsAndRefundsTheStakes(): void
    {
        $this->starts();
        $round = $this->publishARound();
        $duel = $this->playedDuelOf($round);

        $bettor = $this->bettorOutside($duel);
        $before = $this->balance($bettor);
        $this->bets($duel, $bettor, 20);
        self::assertSame($before - 20, $this->balance($bettor));

        $this->next();

        self::assertSame(DuelStatus::Cancelled, $duel->getStatus());
        self::assertStringContainsString('Phase « Samedi — duels » close', (string) $duel->getCancelReason());
        self::assertSame(MarketStatus::Voided, $this->marketOf($duel)?->getStatus());
        self::assertSame($before, $this->balance($bettor));

        // Le tour n'a plus rien en suspens : il est clos, pas « en cours ».
        self::assertSame(RoundStatus::Closed, $round->getStatus());
    }

    #[TestDox('Un duel déjà réglé traverse la clôture sans être touché')]
    public function testASettledDuelSurvivesTheClosingUntouched(): void
    {
        $this->starts();
        $round = $this->publishARound();
        $duel = $this->playedDuelOf($round);

        $recordLeg = self::getContainer()->get(\App\Module\Duels\Service\RecordLeg::class);
        $winner = $duel->getParticipantA();
        $recordLeg($duel, $winner, $winner);
        $recordLeg($duel, $winner, $winner);
        $recordLeg($duel, $winner, $winner);
        self::assertSame(DuelStatus::Settled, $duel->getStatus());

        $this->next();

        self::assertSame(DuelStatus::Settled, $duel->getStatus());
        self::assertNull($duel->getCancelReason());
    }

    #[TestDox('Sans phase suivante, le passage est refusé plutôt que d\'éteindre la salle')]
    public function testWithoutANextPhaseTheMoveIsRefusedRatherThanKillingTheRoom(): void
    {
        $this->starts();

        for ($i = 1; $i < \count($this->event->getPhases()); ++$i) {
            $this->next();
        }

        $this->expectException(InvalidPhase::class);
        $this->expectExceptionMessage('dernière');

        $this->next();
    }

    #[TestDox('Une partie qui n\'est pas lancée n\'a pas de phase suivante')]
    public function testAnEventThatIsNotStartedHasNoNextPhase(): void
    {
        $this->expectException(InvalidPhase::class);
        $this->expectExceptionMessage('lancée');

        $this->next();
    }

    private function starts(): void
    {
        self::getContainer()->get(ChangePhase::class)->start($this->event);
    }

    private function next(): void
    {
        self::getContainer()->get(ChangePhase::class)->next($this->event);
    }

    private function publishARound(): Round
    {
        return self::getContainer()->get(PublishRound::class)(
            $this->event,
            self::getContainer()->get(GenerateRound::class)($this->event),
        );
    }

    private function playedDuelOf(Round $round): Duel
    {
        foreach ($round->getDuels() as $duel) {
            if (!$duel->isJoker()) {
                return $duel;
            }
        }

        self::fail('Le tour n\'a pas de duel joué.');
    }

    /** Le parieur est celui des trois que ce duel n'oppose pas. */
    private function bettorOutside(Duel $duel): Participant
    {
        foreach ([$this->alice, $this->bob, $this->chloe] as $player) {
            if (!$duel->opposes($player)) {
                return $player;
            }
        }

        self::fail('Les trois joueurs sont dans ce duel.');
    }

    private function bets(Duel $duel, Participant $bettor, int $amount): void
    {
        $market = $this->marketOf($duel);
        self::assertNotNull($market);

        self::getContainer()->get(PlaceBet::class)($bettor, $market->getOutcomes()[0], $amount);
    }

    private function marketOf(Duel $duel): ?\App\Module\Betting\Entity\Market
    {
        return self::getContainer()->get(MarketRepository::class)
            ->findOneBySubject(SubjectType::Duel, $duel->getId(), MarketKind::Winner);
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

    /** La n-ième phase du programme, sans détour par un accès nullable. */
    private function phaseAt(int $index): Phase
    {
        $phase = $this->event->getPhases()[$index];
        self::assertInstanceOf(Phase::class, $phase);

        return $phase;
    }
}
