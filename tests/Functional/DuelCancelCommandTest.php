<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Domain\BetStatus;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\MarketStatus;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\BetRepository;
use App\Module\Betting\Repository\LedgerEntryRepository;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Betting\Service\PlaceBet;
use App\Module\Betting\Service\Wallet;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Event\ParticipantJoined;
use App\Module\Duels\Contract\RankedPlayer;
use App\Module\Duels\Contract\RankingReaderInterface;
use App\Module\Duels\Domain\DuelSide;
use App\Module\Duels\Domain\DuelStatus;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Event\DuelAnnounced;
use App\Module\Duels\Service\RecordLeg;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * L'annulation d'un duel par la console, **règlement compris** (MVP-26, #27).
 *
 * C'est la manœuvre que le desk refuse : `Duel::cancel()` et `VoidMarket`
 * renvoient tous deux ici quand le duel est réglé, parce que reprendre des
 * gains versés n'a rien à faire au bout d'un bouton posé sur un bar
 * (doc/13-tickets.md §1). Le chemin est celui de doc/06-paris-et-cotes.md §7 :
 * reprendre les gains, rendre les mises, et sortir le duel du classement.
 *
 * On observe les jetons à la cagnotte et les points au classement — ce que la
 * salle voit, pas ce que les tables contiennent.
 */
final class DuelCancelCommandTest extends KernelTestCase
{
    use StartsTheGame;

    private KernelInterface $testKernel;

    private Event $event;

    private Participant $alice;

    private Participant $bob;

    private Participant $chloe;

    private Participant $diane;

    private Duel $duel;

    /** Les tours déjà posés par le décor : un jeu et un numéro par duel annoncé. */
    private int $rounds = 0;

    protected function setUp(): void
    {
        $this->testKernel = self::bootKernel();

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
        $this->diane = $this->player('Diane');

        self::startTheGame($this->event);
        $this->duel = $this->announce();
    }

    #[TestDox('Un duel réglé s\'annule : les parieurs retrouvent leur cagnotte d\'avant')]
    public function testASettledDuelIsCancelledAndTheBettorsGetTheirWalletBack(): void
    {
        $before = $this->balance($this->chloe);
        $this->bets($this->chloe, 'Alice', 20);
        $this->settle($this->alice);

        self::assertGreaterThan($before, $this->balance($this->chloe));

        $tester = $this->cancels('Match arrangé découvert au dépouillement.');

        $tester->assertCommandIsSuccessful();
        self::assertSame($before, $this->balance($this->chloe));
        self::assertSame(DuelStatus::Cancelled, $this->duel->getStatus());
        self::assertSame(MarketStatus::Voided, $this->market()->getStatus());

        // La commande dit où en est chaque cagnotte qu'elle a touchée : le
        // commissaire répond sans ouvrir un écran à celui qui lui montre son
        // téléphone.
        self::assertStringContainsString(\sprintf('Cagnotte de Chloé : %d jetons.', $before), $tester->getDisplay());
        self::assertStringContainsString('Cagnotte de Alice', $tester->getDisplay());
    }

    #[TestDox('Le vainqueur rend son gain de terrain')]
    public function testTheWinnerGivesBackTheFieldReward(): void
    {
        $before = $this->balance($this->alice);
        $this->settle($this->alice);

        self::assertSame($before + 10, $this->balance($this->alice));

        $this->cancels('Match arrangé.');

        self::assertSame($before, $this->balance($this->alice));
    }

    #[TestDox("Le joker vainqueur ne rend rien : il n'avait rien reçu")]
    public function testAWinningJokerGivesNothingBackBecauseItReceivedNothing(): void
    {
        // Bob tient le joker de ce duel, et il le gagne : le terrain ne lui a
        // versé aucune prime (#135). L'annulation ne doit donc rien lui
        // reprendre — une reprise retirerait des jetons jamais reçus, et le
        // livre est sans écriture à corriger (ADR-003).
        $this->duel = $this->announce(DuelSide::B);

        $before = $this->balance($this->bob);
        $this->settle($this->bob);

        self::assertSame($before, $this->balance($this->bob), 'Le joker vainqueur a touché le gain de terrain.');

        $this->cancels('Match arrangé.');

        self::assertSame(DuelStatus::Cancelled, $this->duel->getStatus());
        self::assertSame($before, $this->balance($this->bob), 'Le joker vainqueur s\'est vu reprendre une prime qu\'il n\'a jamais reçue.');
    }

    #[TestDox('Le net des paris redevient nul des deux côtés : ni gagnant, ni perdant')]
    public function testTheBettingNetGoesBackToZeroOnBothSides(): void
    {
        $chloe = $this->balance($this->chloe);
        $diane = $this->balance($this->diane);

        $this->bets($this->chloe, 'Alice', 20);
        $this->bets($this->diane, 'Bob', 20);
        $this->settle($this->alice);

        // Chloé a gagné, Diane a perdu. Après l'annulation, les deux sont
        // exactement là où elles étaient avant de miser.
        $this->cancels('Match arrangé.');

        self::assertSame(0, $this->bettingNet($this->chloe));
        self::assertSame(0, $this->bettingNet($this->diane));
        self::assertSame($chloe, $this->balance($this->chloe));
        self::assertSame($diane, $this->balance($this->diane));
    }

    #[TestDox('Les mises réglées repassent remboursées')]
    public function testSettledBetsGoBackToRefunded(): void
    {
        $this->bets($this->chloe, 'Alice', 20);
        $this->settle($this->alice);

        $this->cancels('Match arrangé.');

        $bets = self::getContainer()->get(BetRepository::class)->findBy(['market' => $this->market()]);

        self::assertNotEmpty($bets);

        foreach ($bets as $bet) {
            self::assertSame(BetStatus::Refunded, $bet->getStatus());
        }
    }

    #[TestDox('Le duel annulé sort du classement')]
    public function testTheCancelledDuelLeavesTheRanking(): void
    {
        $this->settle($this->alice);

        self::assertSame(4, $this->ranked('Alice')->points);

        $this->cancels('Match arrangé.');

        self::assertSame(0, $this->ranked('Alice')->points);
    }

    #[TestDox('Relancée, la commande ne reprend rien une seconde fois')]
    public function testReplayedTheCommandTakesNothingBackTwice(): void
    {
        $before = $this->balance($this->chloe);
        $this->bets($this->chloe, 'Alice', 20);
        $this->settle($this->alice);

        $this->cancels('Match arrangé.');
        $tester = $this->cancels('Match arrangé.');

        $tester->assertCommandIsSuccessful();
        self::assertSame($before, $this->balance($this->chloe));
    }

    #[TestDox('Un duel qui n\'a pas encore été réglé s\'annule aussi, et rend les mises')]
    public function testADuelNotYetSettledIsAlsoCancelled(): void
    {
        $before = $this->balance($this->chloe);
        $this->bets($this->chloe, 'Alice', 20);

        $tester = $this->cancels('Terrain inondé.');

        $tester->assertCommandIsSuccessful();
        self::assertSame(DuelStatus::Cancelled, $this->duel->getStatus());
        self::assertSame($before, $this->balance($this->chloe));
    }

    #[TestDox('Le motif est obligatoire, et il voyage jusqu\'au duel')]
    public function testTheReasonIsMandatoryAndTravelsToTheDuel(): void
    {
        $refused = $this->cancels('   ');

        self::assertSame(Command::FAILURE, $refused->getStatusCode());
        self::assertSame(DuelStatus::Announced, $this->duel->getStatus());

        $this->cancels('Blessure de Bob.', replay: true);

        self::assertSame('Blessure de Bob.', $this->duel->getCancelReason());
        self::assertTrue($this->duel->isReplayed());
    }

    #[TestDox('Un duel inconnu est refusé')]
    public function testAnUnknownDuelIsRefused(): void
    {
        $tester = new CommandTester((new Application($this->testKernel))->find('betclash:duel:cancel'));
        $tester->execute([
            'code' => $this->event->getJoinCode()->value,
            'duel' => '0192f000-0000-7000-8000-000000000000',
            '--motif' => 'Match arrangé.',
        ]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
    }

    private function cancels(string $reason, bool $replay = false): CommandTester
    {
        $arguments = [
            'code' => $this->event->getJoinCode()->value,
            'duel' => $this->duel->getId()->toRfc4122(),
            '--motif' => $reason,
        ];

        if ($replay) {
            $arguments['--rejouer'] = true;
        }

        $tester = new CommandTester((new Application($this->testKernel))->find('betclash:duel:cancel'));
        $tester->execute($arguments);

        return $tester;
    }

    private function settle(Participant $winner): void
    {
        $recordLeg = self::getContainer()->get(RecordLeg::class);
        $recordLeg($this->duel, $winner, $winner);
        $recordLeg($this->duel, $winner, $winner);
        $recordLeg($this->duel, $winner, $winner);

        self::assertSame(DuelStatus::Settled, $this->duel->getStatus());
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

    private function bettingNet(Participant $participant): int
    {
        $nets = self::getContainer()->get(LedgerEntryRepository::class)->bettingNets($this->event);

        return $nets[$participant->getId()->toRfc4122()] ?? 0;
    }

    private function ranked(string $nickname): RankedPlayer
    {
        foreach (self::getContainer()->get(RankingReaderInterface::class)->individual($this->event) as $row) {
            if ($row->nickname === $nickname) {
                return $row;
            }
        }

        self::fail(\sprintf('« %s » n\'est pas au classement.', $nickname));
    }

    /**
     * Le duel du décor : Alice contre Bob, marché ouvert. `$jokerSide` en fait
     * un duel joker, tenu par le camp nommé (#135).
     */
    private function announce(?DuelSide $jokerSide = null): Duel
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $phase = $this->event->getPhases()[0];
        self::assertNotNull($phase);

        // Un tour par jeu, et un jeu par tour (#133) : chaque duel annoncé par
        // ce décor prend le suivant du catalogue.
        $game = self::getContainer()->get(CatalogueReaderInterface::class)->forDuels($this->event)[$this->rounds];

        $round = Round::published($this->event, $phase, ++$this->rounds, $game->id);
        $entityManager->persist($round);

        $duel = Duel::announce($round, $this->alice, $this->bob, $game->id, 1, 3, [], $jokerSide);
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
