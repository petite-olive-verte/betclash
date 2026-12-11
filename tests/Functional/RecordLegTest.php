<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\MarketStatus;
use App\Module\Betting\Domain\ReferenceType;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\LedgerEntryRepository;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Betting\Service\PlaceBet;
use App\Module\Betting\Service\Wallet;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Event\ParticipantJoined;
use App\Module\Duels\Domain\DuelSide;
use App\Module\Duels\Domain\DuelStatus;
use App\Module\Duels\Domain\RoundStatus;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Event\DuelAnnounced;
use App\Module\Duels\Event\DuelSettled;
use App\Module\Duels\Event\DuelStarted;
use App\Module\Duels\Service\RecordLeg;
use App\Module\Duels\Service\UndoLastLeg;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Tests\Support\SpyBus;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * La chaîne complète d'une manche saisie (MVP-14, doc/03-flow-partie.md §4) :
 * la première ferme le guichet, la dernière fige les points, verse les dix
 * jetons du terrain et règle le marché de toute la salle.
 *
 * C'est le seul endroit du samedi où les trois modules se parlent — Duels dit,
 * Betting paie — et c'est donc là qu'on vérifie que chacun ne prend que sa
 * part : les points à Duels, les jetons à Betting.
 */
final class RecordLegTest extends KernelTestCase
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

    #[TestDox('La première manche démarre le duel et ferme le marché')]
    public function testTheFirstLegStartsTheDuelAndClosesTheMarket(): void
    {
        $this->records($this->alice);

        self::assertSame(DuelStatus::Running, $this->duel->getStatus());
        self::assertSame(1, $this->duel->getScoreA());
        self::assertSame(MarketStatus::Closed, $this->market()->getStatus());
        self::assertCount(1, SpyBus::of(DuelStarted::class));

        // Le tour suit son duel : il est en cours dès la première manche.
        self::assertSame(RoundStatus::Running, $this->duel->getRound()->getStatus());
    }

    #[TestDox('Une manche de plus ne referme pas ce qui est fermé')]
    public function testOneMoreLegDoesNotRecloseWhatIsClosed(): void
    {
        $this->records($this->alice);
        $this->records($this->bob);

        self::assertSame(MarketStatus::Closed, $this->market()->getStatus());
        self::assertCount(1, SpyBus::of(DuelStarted::class));
        self::assertSame(1, $this->duel->getScoreB());
    }

    #[TestDox('La manche décisive règle le duel : points, jetons et marché')]
    public function testTheDecidingLegSettlesTheDuelPointsTokensAndMarket(): void
    {
        // Chloé, qui ne joue pas ce duel, mise sur Alice avant le coup d'envoi.
        $this->bets($this->chloe, 'Alice', 10);

        $this->records($this->alice);
        $this->records($this->bob);
        $this->records($this->alice);
        $this->records($this->alice);

        self::assertSame(DuelStatus::Settled, $this->duel->getStatus());
        self::assertSame($this->alice->getId()->toRfc4122(), $this->duel->getWinner()?->getId()->toRfc4122());

        // Barème de l'édition : 3–1 vaut 3 points au vainqueur, 1 au vaincu.
        self::assertSame(3, $this->duel->getPointsA());
        self::assertSame(1, $this->duel->getPointsB());

        $verdicts = SpyBus::of(DuelSettled::class);

        self::assertCount(1, $verdicts);
        self::assertTrue($verdicts[0]->winnerId->equals($this->alice->getId()));
        self::assertTrue($verdicts[0]->loserId->equals($this->bob->getId()));
        self::assertSame([3, 1], [$verdicts[0]->winnerLegs, $verdicts[0]->loserLegs]);
        self::assertSame([3, 1], [$verdicts[0]->winnerPoints, $verdicts[0]->loserPoints]);

        // Les dix jetons du terrain, au vainqueur et à lui seul.
        $rewards = $this->entries(LedgerKind::DuelWon);

        self::assertCount(1, $rewards);
        self::assertSame(10, $rewards[0]->getAmount());
        self::assertSame(ReferenceType::Duel, $rewards[0]->getReferenceType());
        self::assertTrue($rewards[0]->getReferenceId()?->equals($this->duel->getId()));

        // Le marché est réglé sur le camp d'Alice : Chloé récupère la cagnotte.
        $market = $this->market();

        self::assertSame(MarketStatus::Settled, $market->getStatus());
        self::assertTrue($market->getWinningOutcome()?->getRefParticipantId()?->equals($this->alice->getId()));
        self::assertGreaterThan(100 - 10, $this->balance($this->chloe));

        // Le tour n'avait qu'un duel : il se clôt avec lui.
        self::assertSame(RoundStatus::Closed, $this->duel->getRound()->getStatus());
    }

    #[TestDox('Le vainqueur touche ses dix jetons une seule fois')]
    public function testTheWinnerIsPaidTheirTenTokensOnlyOnce(): void
    {
        $this->records($this->alice);
        $this->records($this->alice);
        $this->records($this->alice);

        // Le verdict redistribué — un message rejoué depuis le journal
        // d'échec : la clé d'idempotence tient la deuxième écriture.
        $verdicts = SpyBus::of(DuelSettled::class);
        self::getContainer()->get(MessageBusInterface::class)->dispatch($verdicts[0]);

        self::assertCount(1, $this->entries(LedgerKind::DuelWon));
        self::assertSame(100 + 10, $this->balance($this->alice));
    }

    #[TestDox('Un duel sans marché se règle quand même')]
    public function testADuelWithoutAMarketSettlesAllTheSame(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $market = $this->market();

        foreach ($market->getOutcomes() as $outcome) {
            $entityManager->remove($outcome);
        }

        $entityManager->remove($market);
        $entityManager->flush();

        $this->records($this->bob);
        $this->records($this->bob);
        $this->records($this->bob);

        self::assertSame(DuelStatus::Settled, $this->duel->getStatus());
        self::assertSame(4, $this->duel->getPointsB());
        self::assertSame(100 + 10, $this->balance($this->bob));
    }

    #[TestDox('Annuler la dernière manche laisse le marché fermé')]
    public function testUndoingTheLastLegLeavesTheMarketClosed(): void
    {
        $this->records($this->alice);
        self::getContainer()->get(UndoLastLeg::class)($this->duel);

        self::assertSame(0, $this->duel->getScoreA());
        self::assertCount(0, $this->duel->getLegs());
        // Le duel a bel et bien commencé, et les cotes ont été vues figées.
        self::assertSame(DuelStatus::Running, $this->duel->getStatus());
        self::assertSame(MarketStatus::Closed, $this->market()->getStatus());

        // La manche annulée a quitté la base, pas seulement la collection.
        self::assertSame([], self::getContainer()
            ->get(EntityManagerInterface::class)
            ->getConnection()
            ->fetchFirstColumn('SELECT id FROM duel_leg'));
    }

    #[TestDox('Un duel joker se saisit comme un autre, et son verdict nomme le camp joker')]
    public function testAJokerDuelIsRecordedAndItsVerdictNamesTheJokerSide(): void
    {
        // Bob tient le joker en face d'Alice, que l'effectif impair laissait
        // seule. Le duel se joue, se saisit et se règle comme un autre (#135).
        $duel = $this->announceJoker();

        self::getContainer()->get(RecordLeg::class)($duel, $this->alice);
        self::getContainer()->get(RecordLeg::class)($duel, $this->bob);
        self::getContainer()->get(RecordLeg::class)($duel, $this->alice);
        self::getContainer()->get(RecordLeg::class)($duel, $this->alice);

        self::assertSame(DuelStatus::Settled, $duel->getStatus());
        self::assertSame($this->alice->getId()->toRfc4122(), $duel->getWinner()?->getId()->toRfc4122());

        // Alice prend le barème de son 3–1 ; Bob, qui tient le joker, ne prend
        // rien — ni point, ni jeton.
        self::assertSame(3, $duel->getPointsA());
        self::assertSame(0, $duel->getPointsB());

        // Le verdict nomme le camp joker : c'est de là que Betting et le
        // classement tirent qu'il n'a rien gagné.
        $verdicts = SpyBus::of(DuelSettled::class);
        self::assertCount(1, $verdicts);
        self::assertTrue($verdicts[0]->jokerId?->equals($this->bob->getId()) ?? false);
    }

    #[TestDox('Le joker qui gagne son duel ne touche pas les dix jetons du terrain, et le marché se règle quand même')]
    public function testAWinningJokerIsPaidNothingAndTheMarketSettlesAllTheSame(): void
    {
        $duel = $this->announceJoker();

        // Chloé mise sur le camp de Bob : les deux camps du marché sont
        // jouables, joker compris (#135).
        $this->betsOn($this->chloe, $this->bob, 10, $this->marketOf($duel));

        $recordLeg = self::getContainer()->get(RecordLeg::class);
        $recordLeg($duel, $this->bob);
        $recordLeg($duel, $this->bob);
        $recordLeg($duel, $this->bob);

        self::assertSame(DuelStatus::Settled, $duel->getStatus());
        self::assertTrue($duel->getWinner()?->getId()->equals($this->bob->getId()));

        // « Ni point, ni jeton » : Bob tenait le joker, il ne touche pas le
        // gain de terrain — aucune ligne n'est écrite pour ce duel.
        $rewards = \array_values(\array_filter(
            $this->entries(LedgerKind::DuelWon),
            static fn (LedgerEntry $entry): bool => $entry->getReferenceId()?->equals($duel->getId()) ?? false,
        ));

        self::assertSame([], $rewards);

        // Le marché, lui, se règle : la salle a parié, elle est payée.
        $market = $this->marketOf($duel);

        self::assertSame(MarketStatus::Settled, $market->getStatus());
        self::assertTrue($market->getWinningOutcome()?->getRefParticipantId()?->equals($this->bob->getId()));
        self::assertGreaterThan(100 - 10, $this->balance($this->chloe));
    }

    private function records(Participant $winner): void
    {
        self::getContainer()->get(RecordLeg::class)($this->duel, $winner, $winner);
    }

    private function bets(Participant $bettor, string $camp, int $amount): void
    {
        $market = $this->market();

        foreach ($market->getOutcomes() as $outcome) {
            if ($outcome->getLabel() === $camp) {
                self::getContainer()->get(PlaceBet::class)($bettor, $outcome, $amount);

                return;
            }
        }

        self::fail(\sprintf('Le marché n\'a pas de camp « %s ».', $camp));
    }

    private function market(): Market
    {
        return $this->marketOf($this->duel);
    }

    private function marketOf(Duel $duel): Market
    {
        $market = self::getContainer()->get(MarketRepository::class)
            ->findOneBySubject(SubjectType::Duel, $duel->getId(), MarketKind::Winner);

        self::assertInstanceOf(Market::class, $market);

        return $market;
    }

    /**
     * La mise posée sur le camp que porte un joueur, quel que soit son libellé :
     * celui du joker en porte la mention, et ce n'est pas ce qu'on vérifie ici.
     */
    private function betsOn(Participant $bettor, Participant $camp, int $amount, Market $market): void
    {
        foreach ($market->getOutcomes() as $outcome) {
            if ($outcome->getRefParticipantId()?->equals($camp->getId()) ?? false) {
                self::getContainer()->get(PlaceBet::class)($bettor, $outcome, $amount);

                return;
            }
        }

        self::fail(\sprintf('Le marché n\'a pas de camp pour « %s ».', $camp->getNickname()));
    }

    /**
     * @return list<LedgerEntry>
     */
    private function entries(LedgerKind $kind): array
    {
        return self::getContainer()->get(LedgerEntryRepository::class)->findBy(['kind' => $kind]);
    }

    private function balance(Participant $participant): int
    {
        return self::getContainer()->get(Wallet::class)->balance($participant);
    }

    /**
     * Le duel du test : Alice contre Bob, en deux manches gagnantes, avec son
     * marché déjà ouvert — c'est l'état où `PublishRound` laisse les choses.
     */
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

    /**
     * Le duel joker du test : Alice, que l'effectif impair laisse seule, contre
     * Bob que l'application a nommé pour tenir le joker — camp B (#135). Son
     * marché est ouvert comme celui d'un autre duel.
     */
    private function announceJoker(): Duel
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $phase = $this->event->getPhases()[0];
        self::assertNotNull($phase);

        // Un autre jeu que celui du premier tour : un jeu ne donne qu'un tour
        // (#133), et la base le tient par une unicité.
        $game = self::getContainer()->get(CatalogueReaderInterface::class)->forDuels($this->event)[1];

        $round = Round::published($this->event, $phase, 2, $game->id);
        $entityManager->persist($round);

        $duel = Duel::announce($round, $this->alice, $this->bob, $game->id, 1, 3, [], DuelSide::B);
        $entityManager->persist($duel);
        $entityManager->flush();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DuelAnnounced(
            $duel->getId(),
            $this->event->getId(),
            $this->alice->getId(),
            'Alice',
            $this->bob->getId(),
            'Bob',
            $this->bob->getId(),
            opensBets: true,
        ));

        SpyBus::forget();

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
