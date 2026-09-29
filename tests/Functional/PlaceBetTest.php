<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Admin\Service\ApplyPenalty;
use App\Module\Betting\Domain\BetStatus;
use App\Module\Betting\Domain\Exception\BetRefused;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\OutcomeDraft;
use App\Module\Betting\Domain\ReferenceType;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\Bet;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Entity\Outcome;
use App\Module\Betting\Event\BetPlaced;
use App\Module\Betting\Event\BetWithdrawn;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\BetRepository;
use App\Module\Betting\Service\CloseMarket;
use App\Module\Betting\Service\MarketPools;
use App\Module\Betting\Service\OpenMarket;
use App\Module\Betting\Service\PlaceBet;
use App\Module\Betting\Service\Wallet;
use App\Module\Betting\Service\WithdrawBet;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Event\ParticipantJoined;
use App\Tests\Support\SpyBus;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Poser et retirer une mise, sous contraintes (doc/06-paris-et-cotes.md §5 et
 * §6, doc/10-securite.md).
 *
 * C'est la transaction sensible du projet : elle touche au livre de comptes,
 * elle décide de la cote des autres, et elle est la seule que quelqu'un aurait
 * intérêt à tordre. Chaque garde a son test.
 */
final class PlaceBetTest extends KernelTestCase
{
    use StartsTheGame;

    private Event $event;

    /** Les deux joueurs du duel : on ne mise pas sur son propre duel. */
    private Participant $alice;

    private Participant $bob;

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
        $this->alice = $this->bettor('Alice');
        $this->bob = $this->bettor('Bob');

        // Sans partie lancée, aucun guichet n'ouvre (MVP-19b, #96) : tout ce
        // qui suit se joue sur une partie en cours, comme le samedi.
        self::startTheGame($this->event);

        SpyBus::forget();
    }

    #[TestDox('Miser débite le livre de comptes et entre dans la cagnotte')]
    public function testStakingDebitsTheLedgerAndEntersThePool(): void
    {
        $market = $this->open();
        $onAlice = $this->outcome($market, 'Alice');

        $bet = $this->place('Chloé', $onAlice, 10);

        self::assertSame(BetStatus::Active, $bet->getStatus());
        self::assertSame(10, $bet->getAmount());
        self::assertSame(100 - 10, $this->balance('Chloé'));

        // Cinq d'amorce plus dix : la cagnotte d'Alice passe à 15 sur 20.
        self::assertSame(15, $this->pools()->pools($market)[$onAlice->getId()->toRfc4122()]);

        // La cote retenue est celle d'avant la mise — indicative, elle sert au
        // feed et à l'historique.
        self::assertSame(2.0, $bet->getOddsAtPlacement());

        $stakes = $this->entries(LedgerKind::BetStake);

        self::assertCount(1, $stakes);
        self::assertSame(-10, $stakes[0]->getAmount());
        self::assertSame(ReferenceType::Bet, $stakes[0]->getReferenceType());
        self::assertTrue($stakes[0]->getReferenceId()?->equals($bet->getId()));

        $placed = SpyBus::of(BetPlaced::class);

        self::assertCount(1, $placed);
        self::assertTrue($placed[0]->betId->equals($bet->getId()));
        self::assertTrue($placed[0]->outcomeId->equals($onAlice->getId()));
        self::assertSame(10, $placed[0]->amount);
    }

    #[TestDox('Le plafond refuse une mise de plus de 20 % du solde')]
    public function testTheCapRefusesAStakeAboveOneFifthOfTheBalance(): void
    {
        $market = $this->open();

        $this->expectException(BetRefused::class);
        $this->expectExceptionMessageMatches('/plafond/');

        $this->place('Chloé', $this->outcome($market, 'Alice'), 21);
    }

    #[TestDox('Fractionner ses mises ne desserre pas le plafond')]
    public function testSplittingStakesDoesNotLoosenTheCap(): void
    {
        $market = $this->open();
        $onAlice = $this->outcome($market, 'Alice');

        for ($i = 0; $i < 4; ++$i) {
            $this->place('Chloé', $onAlice, 5);
        }

        self::assertSame(100 - 20, $this->balance('Chloé'));
        self::assertSame(0, $this->allowance($market, 'Chloé'));

        $this->expectException(BetRefused::class);
        $this->expectExceptionMessageMatches('/plafond/');

        $this->place('Chloé', $onAlice, 1);
    }

    #[TestDox('Le plafond se compte marché par marché')]
    public function testTheCapIsCountedMarketByMarket(): void
    {
        $first = $this->open();
        $second = $this->open();

        $this->place('Chloé', $this->outcome($first, 'Alice'), 20);
        $this->place('Chloé', $this->outcome($second, 'Alice'), 16);

        // Le solde a fondu, donc le second plafond aussi : 20 % de 80.
        self::assertSame(100 - 36, $this->balance('Chloé'));
        self::assertSame(0, $this->allowance($second, 'Chloé'));
    }

    #[TestDox("L'autre camp se ferme dès qu'on en tient un")]
    public function testTheOtherCampClosesAsSoonAsOneIsBacked(): void
    {
        $market = $this->open();

        $this->place('Chloé', $this->outcome($market, 'Alice'), 10);

        $this->expectException(BetRefused::class);
        $this->expectExceptionMessage('Tu as déjà misé sur Alice. Retire ta mise pour changer de camp.');

        $this->place('Chloé', $this->outcome($market, 'Bob'), 10);
    }

    #[TestDox('Renforcer son camp reste permis, sous plafond')]
    public function testReinforcingOnesOwnCampStaysAllowed(): void
    {
        $market = $this->open();
        $onAlice = $this->outcome($market, 'Alice');

        $this->place('Chloé', $onAlice, 10);
        $this->place('Chloé', $onAlice, 5);

        self::assertSame(100 - 15, $this->balance('Chloé'));
        self::assertSame(5, $this->allowance($market, 'Chloé'));

        // Trois mises sur le même camp : le refus de l'autre camp accorde son
        // pluriel sur le nombre de mises, pas sur le nombre de camps.
        $this->place('Chloé', $onAlice, 5);

        $this->expectException(BetRefused::class);
        $this->expectExceptionMessage('Retire tes mises pour changer de camp.');

        $this->place('Chloé', $this->outcome($market, 'Bob'), 1);
    }

    #[TestDox('Le camp tenu se compte marché par marché')]
    public function testTheBackedCampIsCountedMarketByMarket(): void
    {
        $first = $this->open();
        $second = $this->open();

        $this->place('Chloé', $this->outcome($first, 'Alice'), 10);
        $bet = $this->place('Chloé', $this->outcome($second, 'Bob'), 10);

        // Choisir Alice sur un duel n'engage rien sur le duel voisin.
        self::assertSame(BetStatus::Active, $bet->getStatus());
        self::assertSame(100 - 20, $this->balance('Chloé'));
    }

    #[TestDox('Une mise refusée ne laisse aucune trace au livre de comptes')]
    public function testARefusedBetLeavesNoTraceInTheLedger(): void
    {
        $market = $this->open();

        $this->place('Chloé', $this->outcome($market, 'Alice'), 10);

        try {
            $this->place('Chloé', $this->outcome($market, 'Bob'), 10);
            self::fail('La mise sur l\'autre camp aurait dû être refusée.');
        } catch (BetRefused) {
        }

        // La garde refuse avant d'écrire : ni débit, ni ligne de mise.
        self::assertSame(100 - 10, $this->balance('Chloé'));
        self::assertCount(1, $this->entries(LedgerKind::BetStake));
        self::assertCount(1, self::getContainer()->get(BetRepository::class)->actives($market));
    }

    #[TestDox('Le plafond épuisé ne masque pas le refus du camp')]
    public function testAnExhaustedCapDoesNotMaskTheCampRefusal(): void
    {
        $market = $this->open();

        $this->place('Chloé', $this->outcome($market, 'Alice'), 20);

        self::assertSame(0, $this->allowance($market, 'Chloé'));

        // À plafond épuisé, deux refus s'appliquent. C'est celui du camp qui
        // sort : retirer sa mise rend aussi la marge, donc c'est le seul des
        // deux messages qui dit quoi faire.
        $this->expectException(BetRefused::class);
        $this->expectExceptionMessage('Tu as déjà misé sur Alice');

        $this->place('Chloé', $this->outcome($market, 'Bob'), 1);
    }

    #[TestDox('On ne parie pas sur son propre duel')]
    public function testNobodyBetsOnTheirOwnDuel(): void
    {
        $market = $this->open();

        $this->expectException(BetRefused::class);
        $this->expectExceptionMessageMatches('/ton duel/');

        // Alice est un des deux camps : ni sur elle, ni contre elle.
        self::getContainer()->get(PlaceBet::class)($this->alice, $this->outcome($market, 'Bob'), 10);
    }

    #[TestDox('Le porteur du joker ne parie pas sur le duel qu\'il tient')]
    public function testTheJokerHolderDoesNotBetOnTheDuelTheyHold(): void
    {
        // Le marché d'un duel joker : Bob tient le joker, et son camp le dit.
        // La garde ne lit pas la mention, elle lit l'identifiant du camp — le
        // porteur du joker est donc couvert sans ligne nouvelle (#135).
        $market = $this->openJoker();

        $this->expectException(BetRefused::class);
        $this->expectExceptionMessageMatches('/ton duel/');

        self::getContainer()->get(PlaceBet::class)($this->bob, $this->outcome($market, 'Alice'), 10);
    }

    #[TestDox('Un marché fermé refuse les mises')]
    public function testAClosedMarketRefusesStakes(): void
    {
        $market = $this->open();

        self::getContainer()->get(CloseMarket::class)($market);

        $this->expectException(BetRefused::class);
        $this->expectExceptionMessageMatches('/fermé/');

        $this->place('Chloé', $this->outcome($market, 'Alice'), 10);
    }

    #[TestDox("Une mise de zéro jeton n'est pas une mise")]
    public function testAStakeOfZeroTokensIsNotAStake(): void
    {
        $market = $this->open();

        $this->expectException(BetRefused::class);
        $this->expectExceptionMessageMatches('/au moins un jeton/');

        $this->place('Chloé', $this->outcome($market, 'Alice'), 0);
    }

    #[TestDox("Sans jetons, on ne mise pas — et on l'apprend dans ces termes")]
    public function testWithoutTokensThereIsNoStake(): void
    {
        $market = $this->open();
        $this->penalise('Chloé', 98);

        self::assertSame(2, $this->balance('Chloé'));

        $this->expectException(BetRefused::class);
        $this->expectExceptionMessageMatches('/pas assez de jetons/');

        $this->place('Chloé', $this->outcome($market, 'Alice'), 5);
    }

    #[TestDox('Un joueur forfait ne mise plus')]
    public function testAWithdrawnPlayerStopsBetting(): void
    {
        $market = $this->open();
        $chloe = $this->bettor('Chloé');
        $chloe->withdraw();
        $this->entityManager()->flush();

        $this->expectException(BetRefused::class);
        $this->expectExceptionMessageMatches('/plus dans la partie/');

        self::getContainer()->get(PlaceBet::class)($chloe, $this->outcome($market, 'Alice'), 10);
    }

    #[TestDox('Retirer une mise rend les jetons et la sort de la cagnotte')]
    public function testWithdrawingABetGivesTheTokensBackAndLeavesThePool(): void
    {
        $market = $this->open();
        $onAlice = $this->outcome($market, 'Alice');

        $bet = $this->place('Chloé', $onAlice, 20);
        $this->withdraw($bet, 'Chloé');

        self::assertSame(BetStatus::Withdrawn, $bet->getStatus());
        self::assertNotNull($bet->getWithdrawnAt());
        self::assertSame(100, $this->balance('Chloé'));
        self::assertSame(5, $this->pools()->pools($market)[$onAlice->getId()->toRfc4122()]);

        $refunds = $this->entries(LedgerKind::BetWithdrawn);

        self::assertCount(1, $refunds);
        self::assertSame(20, $refunds[0]->getAmount());

        $withdrawn = SpyBus::of(BetWithdrawn::class);

        self::assertCount(1, $withdrawn);
        self::assertTrue($withdrawn[0]->betId->equals($bet->getId()));
        self::assertSame(20, $withdrawn[0]->amount);
    }

    #[TestDox('Retirer rouvre la marge du plafond')]
    public function testWithdrawingReopensTheCapMargin(): void
    {
        $market = $this->open();
        $onAlice = $this->outcome($market, 'Alice');

        $bet = $this->place('Chloé', $onAlice, 20);

        self::assertSame(0, $this->allowance($market, 'Chloé'));

        $this->withdraw($bet, 'Chloé');

        self::assertSame(20, $this->allowance($market, 'Chloé'));
        // Et c'est aussi ce qui rend la main sur le camp : une mise retirée ne
        // tient plus rien, donc l'autre camp se rouvre (MVP-10b).
        self::assertSame(20, $this->place('Chloé', $this->outcome($market, 'Bob'), 20)->getAmount());
    }

    #[TestDox('On ne retire que ses propres mises')]
    public function testOnlyOnesOwnBetsCanBeWithdrawn(): void
    {
        $market = $this->open();
        $bet = $this->place('Chloé', $this->outcome($market, 'Alice'), 10);

        $this->expectException(BetRefused::class);
        $this->expectExceptionMessageMatches('/pas ta mise/');

        $this->withdraw($bet, 'Diane');
    }

    #[TestDox('Une mise retirée ne se retire pas deux fois')]
    public function testAWithdrawnBetIsNotWithdrawnTwice(): void
    {
        $market = $this->open();
        $bet = $this->place('Chloé', $this->outcome($market, 'Alice'), 10);

        $this->withdraw($bet, 'Chloé');

        $this->expectException(BetRefused::class);

        $this->withdraw($bet, 'Chloé');
    }

    #[TestDox("Le coup d'envoi passé, on ne reprend plus ses jetons")]
    public function testOnceTheGameStartsTheTokensStayIn(): void
    {
        $market = $this->open();
        $bet = $this->place('Chloé', $this->outcome($market, 'Alice'), 10);

        self::getContainer()->get(CloseMarket::class)($market);

        $this->expectException(BetRefused::class);
        $this->expectExceptionMessageMatches('/fermé/');

        $this->withdraw($bet, 'Chloé');
    }

    /** Un marché `winner` sur un duel Alice contre Bob. */
    private function open(): Market
    {
        return self::getContainer()->get(OpenMarket::class)(
            $this->event,
            SubjectType::Duel,
            Uuid::v7(),
            MarketKind::Winner,
            [
                OutcomeDraft::player('Alice', $this->alice->getId()),
                OutcomeDraft::player('Bob', $this->bob->getId()),
            ],
        );
    }

    /** Le marché d'un duel joker : Bob tient le joker, Alice lui fait face. */
    private function openJoker(): Market
    {
        return self::getContainer()->get(OpenMarket::class)(
            $this->event,
            SubjectType::Duel,
            Uuid::v7(),
            MarketKind::Winner,
            [
                OutcomeDraft::player('Alice', $this->alice->getId()),
                OutcomeDraft::player('Bob (joker)', $this->bob->getId()),
            ],
        );
    }

    private function place(string $nickname, Outcome $outcome, int $amount): Bet
    {
        return self::getContainer()->get(PlaceBet::class)($this->bettor($nickname), $outcome, $amount);
    }

    private function withdraw(Bet $bet, string $nickname): void
    {
        self::getContainer()->get(WithdrawBet::class)($bet, $this->bettor($nickname));
    }

    private function allowance(Market $market, string $nickname): int
    {
        return self::getContainer()->get(PlaceBet::class)->allowance($market, $this->bettor($nickname))->remaining();
    }

    /** Retire des jetons par la pénalité du commissaire (MVP-26, #27). */
    private function penalise(string $nickname, int $amount): void
    {
        $participant = $this->bettor($nickname);

        self::getContainer()->get(ApplyPenalty::class)(
            $participant,
            0,
            -$amount,
            'Jetons retirés par le commissaire.',
            $participant,
        );
    }

    /**
     * Un parieur, créé à la volée et entré par l'évènement de domaine — donc
     * avec sa cagnotte de départ.
     */
    private function bettor(string $nickname): Participant
    {
        $name = Nickname::fromString($nickname);
        $participant = $this->entityManager()->getRepository(Participant::class)->findOneBy(['nicknameKey' => $name->key]);

        if ($participant instanceof Participant) {
            return $participant;
        }

        $participant = new Participant($this->event, $name, 'renard', ParticipantRole::Player);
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

    private function pools(): MarketPools
    {
        return self::getContainer()->get(MarketPools::class);
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
