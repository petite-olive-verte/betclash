<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Domain\BetStatus;
use App\Module\Betting\Domain\Exception\InvalidMarket;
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
use App\Tests\Support\SpyBus;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Le marché d'un duel, de l'ouverture au règlement
 * (doc/06-paris-et-cotes.md §2, §4, §7, §8).
 *
 * Les mises sont posées ici à la main — `PlaceBet` et ses gardes arrivent au
 * ticket suivant (MVP-10) — mais chacune écrit son débit au livre de comptes,
 * pour que les soldes lus après règlement soient les vrais.
 */
final class MarcheTest extends KernelTestCase
{
    private Event $evenement;

    protected function setUp(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        foreach (LedgerGuard::pose() as $sql) {
            $entityManager->getConnection()->executeStatement($sql);
        }

        $this->evenement = self::getContainer()->get(OlympiadeFixtures::class)->load();

        SpyBus::oublie();
    }

    public function testOuvrirUnMarchePoseLAmorceDeLaMaisonSurChaqueCamp(): void
    {
        $marche = $this->ouvre();

        self::assertSame(MarketStatus::Open, $marche->getStatus());
        self::assertTrue($marche->accepteLesMises());
        self::assertSame(0.20, $marche->getMaxStakeRatio());
        self::assertSame(['Alice', 'Bob'], \array_map(static fn (Outcome $camp): string => $camp->getLabel(), $marche->getOutcomes()));

        $amorces = $this->ecrituresDeLaMaison();

        self::assertCount(2, $amorces);

        foreach ($amorces as $amorce) {
            self::assertSame(-5, $amorce->getAmount());
            self::assertNull($amorce->getParticipant());
            self::assertSame(ReferenceType::Outcome, $amorce->getReferenceType());
        }

        // Cinq contre cinq : la cote existe avant la première mise, et c'est
        // tout l'objet de l'amorce.
        $cotes = $this->pools()->odds($marche);

        self::assertSame(10, $cotes->total());
        self::assertSame(2.0, $cotes->decimal($this->camp($marche, 'Alice')->getId()->toRfc4122()));
        self::assertSame(0.5, $cotes->share($this->camp($marche, 'Bob')->getId()->toRfc4122()));

        self::assertCount(1, SpyBus::de(MarketOpened::class));
        self::assertTrue(SpyBus::de(MarketOpened::class)[0]->marketId->equals($marche->getId()));
    }

    public function testUnDuelAnnonceDeuxFoisNouvrePasUnSecondMarche(): void
    {
        $marche = $this->ouvre();
        $rejeu = $this->ouvre($marche->getSubjectId());

        self::assertTrue($rejeu->getId()->equals($marche->getId()));
        self::assertCount(2, $this->ecrituresDeLaMaison());
        self::assertCount(1, SpyBus::de(MarketOpened::class));
    }

    public function testLesCotesSuiventLesMises(): void
    {
        $marche = $this->ouvre();
        $alice = $this->camp($marche, 'Alice');
        $bob = $this->camp($marche, 'Bob');

        $this->mise('Chloé', $alice, 60);
        $this->mise('Diane', $bob, 20);

        $cotes = $this->pools()->odds($marche);

        self::assertSame(90, $cotes->total());
        self::assertSame(65, $cotes->pool($alice->getId()->toRfc4122()));
        self::assertSame(25, $cotes->pool($bob->getId()->toRfc4122()));
        self::assertEqualsWithDelta(1.38, $cotes->decimal($alice->getId()->toRfc4122()), 0.005);
        self::assertSame(3.6, $cotes->decimal($bob->getId()->toRfc4122()));

        // Le gain affiché compte la mise qu'on s'apprête à poser : miser 10 sur
        // Bob le fait passer de 25 à 35, donc la cote de 3,60 à 2,86.
        self::assertSame(29, $cotes->potentialPayout($bob->getId()->toRfc4122(), 10));
    }

    public function testUneMiseRetireeSortDeLaCagnotte(): void
    {
        $marche = $this->ouvre();
        $alice = $this->camp($marche, 'Alice');

        $mise = $this->mise('Chloé', $alice, 60);

        self::assertSame(65, $this->pools()->pools($marche)[$alice->getId()->toRfc4122()]);

        $mise->withdraw();
        $this->entityManager()->flush();

        self::assertSame(5, $this->pools()->pools($marche)[$alice->getId()->toRfc4122()]);
    }

    public function testLaPremiereMancheFermeLeGuichet(): void
    {
        $marche = $this->ouvre();

        self::getContainer()->get(CloseMarket::class)($marche);

        self::assertSame(MarketStatus::Closed, $marche->getStatus());
        self::assertNotNull($marche->getClosedAt());
        self::assertCount(1, SpyBus::de(MarketClosed::class));

        // Le greffier qui ressaisit une manche ne doit pas tomber sur une
        // erreur : refermer un marché fermé ne fait rien.
        self::getContainer()->get(CloseMarket::class)($marche);

        self::assertCount(1, SpyBus::de(MarketClosed::class));
    }

    public function testReglerUnMarcheDistribueLaCagnotteAuProrata(): void
    {
        $marche = $this->ouvre();
        $alice = $this->camp($marche, 'Alice');
        $bob = $this->camp($marche, 'Bob');

        $surAlice = $this->mise('Chloé', $alice, 60);
        $surBob = $this->mise('Diane', $bob, 20);

        self::getContainer()->get(CloseMarket::class)($marche);
        self::getContainer()->get(SettleMarket::class)($marche, $bob);

        self::assertSame(MarketStatus::Settled, $marche->getStatus());
        self::assertSame($bob->getId()->toRfc4122(), $marche->getWinningOutcome()?->getId()->toRfc4122());

        // La cagnotte entière — amorce comprise — revient au camp de Bob :
        // ceil(20 × 90 / 25) = 72.
        self::assertSame(BetStatus::Won, $surBob->getStatus());
        self::assertSame(72, $surBob->getPayout());
        self::assertSame(BetStatus::Lost, $surAlice->getStatus());
        self::assertSame(0, $surAlice->getPayout());

        self::assertSame(100 - 20 + 72, $this->solde('Diane'));
        self::assertSame(100 - 60, $this->solde('Chloé'));

        $regle = SpyBus::de(MarketSettled::class);

        self::assertCount(1, $regle);
        self::assertSame(72, $regle[0]->totalPaid);
        self::assertTrue($regle[0]->winningOutcomeId->equals($bob->getId()));
    }

    public function testLaMaisonPaieLesJetonsDArrondi(): void
    {
        $marche = $this->ouvre();
        $bob = $this->camp($marche, 'Bob');

        // Onze mises d'un jeton : la cagnotte de Bob monte à 16 sur un total de
        // 21, et `ceil` rend 2 à chacun. La maison complète le jeton manquant.
        for ($i = 0; $i < 11; ++$i) {
            $this->mise('Chloé', $bob, 1);
        }

        self::getContainer()->get(CloseMarket::class)($marche);
        self::getContainer()->get(SettleMarket::class)($marche, $bob);

        self::assertSame(100 - 11 + 22, $this->solde('Chloé'));

        $arrondi = $this->ecritures(LedgerKind::HouseRounding);

        self::assertCount(1, $arrondi);
        self::assertSame(-1, $arrondi[0]->getAmount());
        self::assertNull($arrondi[0]->getParticipant());
    }

    public function testPersonneNyCroyaitLaisseLaCagnotteALaMaison(): void
    {
        $marche = $this->ouvre();
        $alice = $this->camp($marche, 'Alice');
        $bob = $this->camp($marche, 'Bob');

        $surAlice = $this->mise('Chloé', $alice, 40);

        self::getContainer()->get(CloseMarket::class)($marche);
        self::getContainer()->get(SettleMarket::class)($marche, $bob);

        self::assertSame(BetStatus::Lost, $surAlice->getStatus());
        self::assertSame(100 - 40, $this->solde('Chloé'));
        self::assertSame([], $this->ecritures(LedgerKind::BetPayout));
        self::assertSame([], $this->ecritures(LedgerKind::HouseRounding));
        self::assertSame(0, SpyBus::de(MarketSettled::class)[0]->totalPaid);
    }

    public function testUnReglementNeSeRejouePas(): void
    {
        $marche = $this->ouvre();
        $bob = $this->camp($marche, 'Bob');

        $this->mise('Diane', $bob, 20);
        self::getContainer()->get(CloseMarket::class)($marche);
        self::getContainer()->get(SettleMarket::class)($marche, $bob);

        $this->expectException(InvalidMarketTransition::class);

        self::getContainer()->get(SettleMarket::class)($marche, $bob);
    }

    public function testAnnulerUnMarcheRendChaqueMiseEtDitPourquoi(): void
    {
        $marche = $this->ouvre();
        $alice = $this->camp($marche, 'Alice');
        $bob = $this->camp($marche, 'Bob');

        $surAlice = $this->mise('Chloé', $alice, 60);
        $this->mise('Diane', $bob, 20);

        self::getContainer()->get(VoidMarket::class)($marche, 'Forfait de Bob');

        self::assertSame(MarketStatus::Voided, $marche->getStatus());
        self::assertSame('Forfait de Bob', $marche->getVoidReason());
        self::assertSame(BetStatus::Refunded, $surAlice->getStatus());
        self::assertSame(100, $this->solde('Chloé'));
        self::assertSame(100, $this->solde('Diane'));

        $annule = SpyBus::de(MarketVoided::class);

        self::assertCount(1, $annule);
        self::assertSame(80, $annule[0]->totalRefunded);
        self::assertSame('Forfait de Bob', $annule[0]->reason);
    }

    public function testUnMarcheFermeSAnnuleEncore(): void
    {
        $marche = $this->ouvre();
        $bob = $this->camp($marche, 'Bob');

        $this->mise('Diane', $bob, 20);
        self::getContainer()->get(CloseMarket::class)($marche);
        self::getContainer()->get(VoidMarket::class)($marche, 'Égalité après trois manches');

        self::assertSame(MarketStatus::Voided, $marche->getStatus());
        self::assertSame(100, $this->solde('Diane'));
    }

    public function testUneAnnulationRejoueeNeRembourseQuUneFois(): void
    {
        $marche = $this->ouvre();
        $bob = $this->camp($marche, 'Bob');

        $this->mise('Diane', $bob, 20);
        self::getContainer()->get(VoidMarket::class)($marche, 'Duel rejoué');
        self::getContainer()->get(VoidMarket::class)($marche, 'Duel rejoué');

        self::assertSame(100, $this->solde('Diane'));
        self::assertCount(1, $this->ecritures(LedgerKind::BetRefund));
        self::assertCount(1, SpyBus::de(MarketVoided::class));
    }

    public function testUnMarcheRegleNeSAnnulePasParCeChemin(): void
    {
        $marche = $this->ouvre();
        $bob = $this->camp($marche, 'Bob');

        $this->mise('Diane', $bob, 20);
        self::getContainer()->get(CloseMarket::class)($marche);
        self::getContainer()->get(SettleMarket::class)($marche, $bob);

        $this->expectException(InvalidMarket::class);
        $this->expectExceptionMessageMatches('/commande console/');

        self::getContainer()->get(VoidMarket::class)($marche, 'Match arrangé');
    }

    private function ouvre(?Uuid $duelId = null): Market
    {
        return self::getContainer()->get(OpenMarket::class)(
            $this->evenement,
            SubjectType::Duel,
            $duelId ?? Uuid::v7(),
            MarketKind::Winner,
            [
                OutcomeDraft::joueur('Alice', Uuid::v7()),
                OutcomeDraft::joueur('Bob', Uuid::v7()),
            ],
        );
    }

    /**
     * Pose une mise comme le fera `PlaceBet` (MVP-10) : la ligne du pari et le
     * débit du livre de comptes, ensemble.
     */
    private function mise(string $pseudo, Outcome $camp, int $montant): Bet
    {
        $parieur = $this->parieur($pseudo);
        $cote = $this->pools()->odds($camp->getMarket())->decimal($camp->getId()->toRfc4122());

        $mise = new Bet($camp, $parieur, $montant, $cote);
        $this->entityManager()->persist($mise);

        self::getContainer()->get(Ledger::class)->append(new LedgerEntry(
            $parieur->getEvent(),
            $parieur,
            -$montant,
            LedgerKind::BetStake,
            IdempotencyKey::fromString('stake:bet:'.$mise->getId()->toRfc4122()),
            \sprintf('−%d · mise sur %s', $montant, $camp->getLabel()),
            ReferenceType::Bet,
            $mise->getId(),
        ));

        return $mise;
    }

    /**
     * Un parieur, créé à la volée. Il entre par l'évènement de domaine, donc
     * avec sa cagnotte de départ : l'entrée par le code de partie a son propre
     * test, et passer par le navigateur redémarrerait le noyau — donc
     * détacherait le marché qu'on est en train de tenir.
     */
    private function parieur(string $pseudo): Participant
    {
        $nom = Nickname::fromString($pseudo);
        $participant = $this->entityManager()->getRepository(Participant::class)->findOneBy(['nicknameKey' => $nom->key]);

        if ($participant instanceof Participant) {
            return $participant;
        }

        $participant = new Participant($this->evenement, $nom, 'renard', ParticipantRole::Spectator);
        $this->entityManager()->persist($participant);
        $this->entityManager()->flush();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(
            new ParticipantJoined($participant->getId(), $this->evenement->getId(), $participant->getRole()),
        );

        return $participant;
    }

    private function camp(Market $marche, string $label): Outcome
    {
        foreach ($marche->getOutcomes() as $camp) {
            if ($label === $camp->getLabel()) {
                return $camp;
            }
        }

        self::fail(\sprintf('Le marché n\'a pas de camp « %s ».', $label));
    }

    private function solde(string $pseudo): int
    {
        return self::getContainer()->get(Wallet::class)->balance($this->parieur($pseudo));
    }

    /**
     * @return list<LedgerEntry>
     */
    private function ecritures(LedgerKind $kind): array
    {
        return $this->entityManager()->getRepository(LedgerEntry::class)->findBy(['kind' => $kind]);
    }

    /**
     * @return list<LedgerEntry>
     */
    private function ecrituresDeLaMaison(): array
    {
        return $this->ecritures(LedgerKind::HouseSeed);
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
