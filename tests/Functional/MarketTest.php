<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Domain\BetStatus;
use App\Module\Betting\Domain\Exception\InvalidMarketTransition;
use App\Module\Betting\Domain\IdempotencyKey;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\MarketStatus;
use App\Module\Betting\Domain\OutcomeDraft;
use App\Module\Betting\Domain\ReferenceType;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\Bet;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Entity\Outcome;
use App\Module\Betting\Event\MarketClosed;
use App\Module\Betting\Event\MarketOpened;
use App\Module\Betting\Event\MarketSettled;
use App\Module\Betting\Event\MarketVoided;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Betting\Service\CloseMarket;
use App\Module\Betting\Service\Ledger;
use App\Module\Betting\Service\MarketPools;
use App\Module\Betting\Service\OpenMarket;
use App\Module\Betting\Service\SettleMarket;
use App\Module\Betting\Service\VoidMarket;
use App\Module\Betting\Service\Wallet;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Event\ParticipantJoined;
use App\Module\Duels\Event\DuelAnnounced;
use App\Tests\Support\SpyBus;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Le marché d'un duel, de l'ouverture au règlement
 * (doc/06-paris-et-cotes.md §2, §4, §7, §8).
 *
 * Les mises sont posées ici à la main, sans passer par `PlaceBet` : ce test
 * regarde des cagnottes chargées, bien au-delà du plafond de 20 % qu'on
 * n'atteindrait pas avec quatre parieurs. Les gardes de la pose ont leur
 * propre test (`PlaceBetTest`). Chaque mise écrit tout de même son débit au
 * livre de comptes, pour que les soldes lus après règlement soient les vrais.
 */
final class MarketTest extends KernelTestCase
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

        SpyBus::forget();
    }

    #[TestDox("Ouvrir un marché pose l'amorce de la maison sur chaque camp")]
    public function testOpeningAMarketSeedsTheHouseOnEveryOutcome(): void
    {
        $market = $this->open();

        self::assertSame(MarketStatus::Open, $market->getStatus());
        self::assertTrue($market->acceptsBets());
        self::assertSame(0.20, $market->getMaxStakeRatio());
        self::assertSame(['Alice', 'Bob'], \array_map(static fn (Outcome $outcome): string => $outcome->getLabel(), $market->getOutcomes()));

        $seeds = $this->houseEntries();

        self::assertCount(2, $seeds);

        foreach ($seeds as $seed) {
            self::assertSame(-5, $seed->getAmount());
            self::assertNull($seed->getParticipant());
            self::assertSame(ReferenceType::Outcome, $seed->getReferenceType());
        }

        // Cinq contre cinq : la cote existe avant la première mise, et c'est
        // tout l'objet de l'amorce.
        $odds = $this->pools()->odds($market);

        self::assertSame(10, $odds->total());
        self::assertSame(2.0, $odds->decimal($this->outcome($market, 'Alice')->getId()->toRfc4122()));
        self::assertSame(0.5, $odds->share($this->outcome($market, 'Bob')->getId()->toRfc4122()));

        self::assertCount(1, SpyBus::of(MarketOpened::class));
        self::assertTrue(SpyBus::of(MarketOpened::class)[0]->marketId->equals($market->getId()));
    }

    #[TestDox("Le marché d'un duel joker nomme le camp qui tient le joker")]
    public function testAJokerDuelOpensItsMarketWithTheJokerCampNamed(): void
    {
        $duelId = Uuid::v7();
        $alice = $this->bettor('Alice');
        $bob = $this->bettor('Bob');

        // L'annonce d'un duel joker : deux camps comme un autre, et la marque
        // qui dit lequel des deux tient le joker (#135).
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DuelAnnounced(
            $duelId,
            $this->event->getId(),
            $alice->getId(),
            'Alice',
            $bob->getId(),
            'Bob',
            $bob->getId(),
            opensBets: true,
        ));

        $market = self::getContainer()->get(MarketRepository::class)
            ->findOneBySubject(SubjectType::Duel, $duelId, MarketKind::Winner);

        self::assertInstanceOf(Market::class, $market);

        // Le camp du joker porte la mention, l'autre reste le pseudo nu : la
        // salle parie sur les deux, et elle sait sur quoi elle parie.
        self::assertSame(
            ['Alice', 'Bob (joker)'],
            \array_map(static fn (Outcome $outcome): string => $outcome->getLabel(), $market->getOutcomes()),
        );

        // Le camp reste celui du joueur : c'est son identifiant que la garde
        // « on ne parie pas sur son duel » regarde, et le règlement aussi.
        self::assertTrue($this->outcome($market, 'Bob (joker)')->getRefParticipantId()?->equals($bob->getId()));
    }

    #[TestDox("Un duel annoncé deux fois n'ouvre pas un second marché")]
    public function testADuelAnnouncedTwiceDoesNotOpenASecondMarket(): void
    {
        $market = $this->open();
        $replay = $this->open($market->getSubjectId());

        self::assertTrue($replay->getId()->equals($market->getId()));
        self::assertCount(2, $this->houseEntries());
        self::assertCount(1, SpyBus::of(MarketOpened::class));
    }

    #[TestDox('Les cotes suivent les mises')]
    public function testOddsFollowTheBets(): void
    {
        $market = $this->open();
        $alice = $this->outcome($market, 'Alice');
        $bob = $this->outcome($market, 'Bob');

        $this->bet('Chloé', $alice, 60);
        $this->bet('Diane', $bob, 20);

        $odds = $this->pools()->odds($market);

        self::assertSame(90, $odds->total());
        self::assertSame(65, $odds->pool($alice->getId()->toRfc4122()));
        self::assertSame(25, $odds->pool($bob->getId()->toRfc4122()));
        self::assertEqualsWithDelta(1.38, $odds->decimal($alice->getId()->toRfc4122()), 0.005);
        self::assertSame(3.6, $odds->decimal($bob->getId()->toRfc4122()));

        // Le gain affiché compte la mise qu'on s'apprête à poser : miser 10 sur
        // Bob le fait passer de 25 à 35, donc la cote de 3,60 à 2,86.
        self::assertSame(29, $odds->potentialPayout($bob->getId()->toRfc4122(), 10));
    }

    #[TestDox('Une mise retirée sort de la cagnotte')]
    public function testAWithdrawnBetLeavesThePool(): void
    {
        $market = $this->open();
        $alice = $this->outcome($market, 'Alice');

        $bet = $this->bet('Chloé', $alice, 60);

        self::assertSame(65, $this->pools()->pools($market)[$alice->getId()->toRfc4122()]);

        $bet->withdraw();
        $this->entityManager()->flush();

        self::assertSame(5, $this->pools()->pools($market)[$alice->getId()->toRfc4122()]);
    }

    #[TestDox('La première manche ferme le guichet')]
    public function testTheFirstLegClosesTheCounter(): void
    {
        $market = $this->open();

        self::getContainer()->get(CloseMarket::class)($market);

        self::assertSame(MarketStatus::Closed, $market->getStatus());
        self::assertNotNull($market->getClosedAt());
        self::assertCount(1, SpyBus::of(MarketClosed::class));

        // Le greffier qui ressaisit une manche ne doit pas tomber sur une
        // erreur : refermer un marché fermé ne fait rien.
        self::getContainer()->get(CloseMarket::class)($market);

        self::assertCount(1, SpyBus::of(MarketClosed::class));
    }

    #[TestDox('Régler un marché distribue la cagnotte au prorata')]
    public function testSettlingAMarketSharesThePoolProRata(): void
    {
        $market = $this->open();
        $alice = $this->outcome($market, 'Alice');
        $bob = $this->outcome($market, 'Bob');

        $onAlice = $this->bet('Chloé', $alice, 60);
        $onBob = $this->bet('Diane', $bob, 20);

        self::getContainer()->get(CloseMarket::class)($market);
        self::getContainer()->get(SettleMarket::class)($market, $bob);

        self::assertSame(MarketStatus::Settled, $market->getStatus());
        self::assertSame($bob->getId()->toRfc4122(), $market->getWinningOutcome()?->getId()->toRfc4122());

        // La cagnotte entière — amorce comprise — revient au camp de Bob :
        // ceil(20 × 90 / 25) = 72.
        self::assertSame(BetStatus::Won, $onBob->getStatus());
        self::assertSame(72, $onBob->getPayout());
        self::assertSame(BetStatus::Lost, $onAlice->getStatus());
        self::assertSame(0, $onAlice->getPayout());

        self::assertSame(100 - 20 + 72, $this->balance('Diane'));
        self::assertSame(100 - 60, $this->balance('Chloé'));

        $settled = SpyBus::of(MarketSettled::class);

        self::assertCount(1, $settled);
        self::assertSame(72, $settled[0]->totalPaid);
        self::assertTrue($settled[0]->winningOutcomeId->equals($bob->getId()));
    }

    #[TestDox("La maison paie les jetons d'arrondi")]
    public function testTheHousePaysTheRoundingTokens(): void
    {
        $market = $this->open();
        $bob = $this->outcome($market, 'Bob');

        // Onze mises d'un jeton : la cagnotte de Bob monte à 16 sur un total de
        // 21, et `ceil` rend 2 à chacun. La maison complète le jeton manquant.
        for ($i = 0; $i < 11; ++$i) {
            $this->bet('Chloé', $bob, 1);
        }

        self::getContainer()->get(CloseMarket::class)($market);
        self::getContainer()->get(SettleMarket::class)($market, $bob);

        self::assertSame(100 - 11 + 22, $this->balance('Chloé'));

        $rounding = $this->entries(LedgerKind::HouseRounding);

        self::assertCount(1, $rounding);
        self::assertSame(-1, $rounding[0]->getAmount());
        self::assertNull($rounding[0]->getParticipant());
    }

    #[TestDox("Personne n'y croyait : la cagnotte reste à la maison")]
    public function testNobodyBelievedItLeavesThePoolToTheHouse(): void
    {
        $market = $this->open();
        $alice = $this->outcome($market, 'Alice');
        $bob = $this->outcome($market, 'Bob');

        $onAlice = $this->bet('Chloé', $alice, 40);

        self::getContainer()->get(CloseMarket::class)($market);
        self::getContainer()->get(SettleMarket::class)($market, $bob);

        self::assertSame(BetStatus::Lost, $onAlice->getStatus());
        self::assertSame(100 - 40, $this->balance('Chloé'));
        self::assertSame([], $this->entries(LedgerKind::BetPayout));
        self::assertSame([], $this->entries(LedgerKind::HouseRounding));
        self::assertSame(0, SpyBus::of(MarketSettled::class)[0]->totalPaid);
    }

    #[TestDox('Un règlement ne se rejoue pas')]
    public function testASettlementIsNotReplayed(): void
    {
        $market = $this->open();
        $bob = $this->outcome($market, 'Bob');

        $this->bet('Diane', $bob, 20);
        self::getContainer()->get(CloseMarket::class)($market);
        self::getContainer()->get(SettleMarket::class)($market, $bob);

        $this->expectException(InvalidMarketTransition::class);

        self::getContainer()->get(SettleMarket::class)($market, $bob);
    }

    #[TestDox('Annuler un marché rend chaque mise et dit pourquoi')]
    public function testVoidingAMarketRefundsEveryBetAndSaysWhy(): void
    {
        $market = $this->open();
        $alice = $this->outcome($market, 'Alice');
        $bob = $this->outcome($market, 'Bob');

        $onAlice = $this->bet('Chloé', $alice, 60);
        $this->bet('Diane', $bob, 20);

        self::getContainer()->get(VoidMarket::class)($market, 'Forfait de Bob');

        self::assertSame(MarketStatus::Voided, $market->getStatus());
        self::assertSame('Forfait de Bob', $market->getVoidReason());
        self::assertSame(BetStatus::Refunded, $onAlice->getStatus());
        self::assertSame(100, $this->balance('Chloé'));
        self::assertSame(100, $this->balance('Diane'));

        $voided = SpyBus::of(MarketVoided::class);

        self::assertCount(1, $voided);
        self::assertSame(80, $voided[0]->totalRefunded);
        self::assertSame('Forfait de Bob', $voided[0]->reason);
    }

    #[TestDox("Un marché fermé s'annule encore")]
    public function testAClosedMarketCanStillBeVoided(): void
    {
        $market = $this->open();
        $bob = $this->outcome($market, 'Bob');

        $this->bet('Diane', $bob, 20);
        self::getContainer()->get(CloseMarket::class)($market);
        self::getContainer()->get(VoidMarket::class)($market, 'Égalité après trois manches');

        self::assertSame(MarketStatus::Voided, $market->getStatus());
        self::assertSame(100, $this->balance('Diane'));
    }

    #[TestDox("Une annulation rejouée ne rembourse qu'une fois")]
    public function testAReplayedVoidRefundsOnlyOnce(): void
    {
        $market = $this->open();
        $bob = $this->outcome($market, 'Bob');

        $this->bet('Diane', $bob, 20);
        self::getContainer()->get(VoidMarket::class)($market, 'Duel rejoué');
        self::getContainer()->get(VoidMarket::class)($market, 'Duel rejoué');

        self::assertSame(100, $this->balance('Diane'));
        self::assertCount(1, $this->entries(LedgerKind::BetRefund));
        self::assertCount(1, SpyBus::of(MarketVoided::class));
    }

    #[TestDox("Un marché réglé s'annule en reprenant les gains, puis en rendant les mises")]
    public function testASettledMarketIsVoidedByClawingBackThenRefunding(): void
    {
        $market = $this->open();
        $bob = $this->outcome($market, 'Bob');

        $this->bet('Diane', $bob, 20);
        self::getContainer()->get(CloseMarket::class)($market);
        self::getContainer()->get(SettleMarket::class)($market, $bob);

        self::assertGreaterThan(100, $this->balance('Diane'));

        // L'annulation après coup (MVP-26, doc/06-paris-et-cotes.md §7). La
        // garde qui tenait le desk à l'écart n'a pas disparu : elle vit chez
        // `Duel::cancel()`, et c'est la commande console qui passe par ici.
        self::getContainer()->get(VoidMarket::class)($market, 'Match arrangé');

        self::assertSame(MarketStatus::Voided, $market->getStatus());
        self::assertSame(100, $this->balance('Diane'));
        self::assertCount(1, $this->entries(LedgerKind::PayoutClawback));
    }

    private function open(?Uuid $duelId = null): Market
    {
        return self::getContainer()->get(OpenMarket::class)(
            $this->event,
            SubjectType::Duel,
            $duelId ?? Uuid::v7(),
            MarketKind::Winner,
            [
                OutcomeDraft::player('Alice', Uuid::v7()),
                OutcomeDraft::player('Bob', Uuid::v7()),
            ],
        );
    }

    /**
     * Pose une mise comme le fait `PlaceBet`, sans ses gardes : la ligne du
     * pari et le débit du livre de comptes, ensemble.
     */
    private function bet(string $nickname, Outcome $outcome, int $amount): Bet
    {
        $bettor = $this->bettor($nickname);
        $odd = $this->pools()->odds($outcome->getMarket())->decimal($outcome->getId()->toRfc4122());

        $bet = new Bet($outcome, $bettor, $amount, $odd);
        $this->entityManager()->persist($bet);

        self::getContainer()->get(Ledger::class)->append(new LedgerEntry(
            $bettor->getEvent(),
            $bettor,
            -$amount,
            LedgerKind::BetStake,
            IdempotencyKey::stake($bet->getId()),
            \sprintf('−%d · mise sur %s', $amount, $outcome->getLabel()),
            ReferenceType::Bet,
            $bet->getId(),
        ));

        return $bet;
    }

    /**
     * Un parieur, créé à la volée. Il entre par l'évènement de domaine, donc
     * avec sa cagnotte de départ : l'entrée par le code de partie a son propre
     * test, et passer par le navigateur redémarrerait le noyau — donc
     * détacherait le marché qu'on est en train de tenir.
     */
    private function bettor(string $nickname): Participant
    {
        $name = Nickname::fromString($nickname);
        $participant = $this->entityManager()->getRepository(Participant::class)->findOneBy(['nicknameKey' => $name->key]);

        if ($participant instanceof Participant) {
            return $participant;
        }

        $participant = new Participant($this->event, $name, 'renard', ParticipantRole::Spectator);
        $this->entityManager()->persist($participant);
        $this->entityManager()->flush();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(
            new ParticipantJoined($participant->getId(), $this->event->getId(), $participant->getRole()),
        );

        return $participant;
    }

    private function outcome(Market $market, string $label): Outcome
    {
        foreach ($market->getOutcomes() as $outcome) {
            if ($label === $outcome->getLabel()) {
                return $outcome;
            }
        }

        self::fail(\sprintf('Le marché n\'a pas de camp « %s ».', $label));
    }

    private function balance(string $nickname): int
    {
        return self::getContainer()->get(Wallet::class)->balance($this->bettor($nickname));
    }

    /**
     * @return list<LedgerEntry>
     */
    private function entries(LedgerKind $kind): array
    {
        return $this->entityManager()->getRepository(LedgerEntry::class)->findBy(['kind' => $kind]);
    }

    /**
     * @return list<LedgerEntry>
     */
    private function houseEntries(): array
    {
        return $this->entries(LedgerKind::HouseSeed);
    }

    private function pools(): MarketPools
    {
        return self::getContainer()->get(MarketPools::class);
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
