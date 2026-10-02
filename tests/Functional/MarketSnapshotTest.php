<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Contract\MarketCamp;
use App\Module\Betting\Contract\MarketLocatorInterface;
use App\Module\Betting\Contract\MarketSnapshot;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\MarketStatus;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Betting\Service\PlaceBet;
use App\Module\Betting\Service\WithdrawBet;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\EventRepository;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Service\GenerateRound;
use App\Module\Duels\Service\PublishRound;
use App\Module\Duels\Service\RecordLeg;
use App\Tests\Support\Avatars;
use App\Tests\Support\SpyHub;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Ce que Betting laisse lire de ses marchés à l'écran maître (MVP-18).
 *
 * On l'observe par l'interface publique du contrat, jamais par ses requêtes :
 * ce qui compte est qu'un duel sans marché n'ait pas d'entrée, qu'un marché
 * réglé cesse de porter des cotes, et que le bandeau des dernières mises
 * survive au règlement — trois promesses dont le mur dépend directement.
 */
final class MarketSnapshotTest extends WebTestCase
{
    use StartsTheGame;

    private KernelBrowser $client;

    private string $code;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        SpyHub::forget();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        foreach (LedgerGuard::install() as $sql) {
            $entityManager->getConnection()->executeStatement($sql);
        }

        $this->code = self::getContainer()->get(OlympiadeFixtures::class)->load()->getJoinCode()->value;

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();

        foreach (['Alice', 'Bob', 'Chloé'] as $nickname) {
            $this->joins($nickname);
        }

        // Une spectatrice, qui n'est jamais appariée : c'est elle qui parie,
        // quel que soit l'appariement du jour.
        $this->joins('Zoé', 'spectator');
    }

    #[TestDox("Un duel a l'instantané de son marché, cotes et cagnotte comprises")]
    public function testADuelCarriesTheSnapshotOfItsMarket(): void
    {
        $duel = $this->playedDuelOf($this->publishARound());

        $snapshot = $this->snapshotOf($duel);

        self::assertTrue($snapshot->isPriced());
        // Deux camps, à parts égales : l'amorce de la maison, +5 sur chacun.
        self::assertCount(2, $snapshot->camps);
        self::assertSame(10, $snapshot->total);
        self::assertSame(MarketStatus::Open, $snapshot->status);
    }

    #[TestDox('Un duel joker a son entrée et sa cote, comme un duel ordinaire')]
    public function testAJokerDuelHasItsEntryAndItsOdds(): void
    {
        $round = $this->publishARound();
        $joker = $this->jokerOf($round);

        $snapshots = self::getContainer()->get(MarketLocatorInterface::class)
            ->snapshotsOfDuels($this->event(), [$joker->getId()->toRfc4122()]);

        $snapshot = $snapshots[$joker->getId()->toRfc4122()] ?? null;

        self::assertInstanceOf(MarketSnapshot::class, $snapshot);

        // Deux camps amorcés à parts égales, comme partout : la salle parie sur
        // un duel joker comme sur un autre (#135).
        self::assertTrue($snapshot->isPriced());
        self::assertCount(2, $snapshot->camps);
        self::assertSame(10, $snapshot->total);
        self::assertSame(MarketStatus::Open, $snapshot->status);

        // Et l'un des deux camps dit qu'il tient le joker.
        $labels = \array_map(static fn (MarketCamp $camp): string => $camp->label, $snapshot->camps);

        self::assertCount(1, \array_filter($labels, static fn (string $label): bool => \str_ends_with($label, ' (joker)')));
    }

    #[TestDox('Le bandeau porte la mise, avec son parieur, son camp et son montant')]
    public function testTheFeedCarriesTheStakeItsBettorItsCampAndItsAmount(): void
    {
        $duel = $this->playedDuelOf($this->publishARound());
        $this->betsOn($duel, 'Zoé', 12);

        $stakes = $this->snapshotOf($duel)->lastStakes;

        self::assertCount(1, $stakes);
        self::assertSame('Zoé', $stakes[0]->nickname);
        self::assertSame(12, $stakes[0]->amount);
    }

    #[TestDox('Une mise retirée quitte le bandeau : elle a quitté la cagnotte')]
    public function testAWithdrawnStakeLeavesTheFeed(): void
    {
        $duel = $this->playedDuelOf($this->publishARound());
        $bet = $this->betsOn($duel, 'Zoé', 12);

        self::getContainer()->get(WithdrawBet::class)($bet, $this->participant('Zoé'));

        self::assertSame([], $this->snapshotOf($duel)->lastStakes);
    }

    #[TestDox('Un marché réglé ne porte plus de cote, mais raconte sa fin')]
    public function testASettledMarketCarriesNoOddsButTellsItsEnd(): void
    {
        $duel = $this->playedDuelOf($this->publishARound());
        $this->betsOn($duel, 'Zoé', 12);
        $this->settle($duel);

        $snapshot = $this->snapshotOf($duel);

        // Une cagnotte est la somme des mises encore posées ; réglée, il n'en
        // reste que l'amorce de la maison — et « 2,00 » serait une cote que
        // personne n'a jamais vue.
        self::assertFalse($snapshot->isPriced());
        self::assertSame([], $snapshot->camps);
        self::assertSame(0, $snapshot->total);
        self::assertNotNull($snapshot->winningCamp);
    }

    #[TestDox('Le bandeau survit au règlement : la salle regarde le mur à cet instant')]
    public function testTheFeedSurvivesTheSettlement(): void
    {
        $duel = $this->playedDuelOf($this->publishARound());
        $this->betsOn($duel, 'Zoé', 12);
        $this->settle($duel);

        // C'est toute la raison du filtre « non retirées » : au règlement
        // chaque mise passe `won` ou `lost`, et un filtre sur les actives
        // viderait le bandeau au moment où il compte le plus.
        self::assertCount(1, $this->snapshotOf($duel)->lastStakes);
    }

    #[TestDox('Un marché réglé dit combien de parieurs il a payés, et de combien')]
    public function testASettledMarketSaysHowManyBettorsItPaidAndHowMuch(): void
    {
        $duel = $this->playedDuelOf($this->publishARound());
        $bet = $this->betsOn($duel, 'Zoé', 12);

        // Zoé mise sur un camp, et c'est ce camp-là qu'on fait gagner : le
        // décompte des payés est alors connu d'avance, et non subi.
        $backed = $bet->getOutcome()->getRefParticipantId();
        self::assertNotNull($backed);
        $this->settleInFavourOf($duel, $backed->toRfc4122());

        $snapshot = $this->snapshotOf($duel);

        self::assertSame(1, $snapshot->paidBettors);
        // Cagnotte : 12 de Zoé plus 5 d'amorce sur son camp, 5 sur l'autre,
        // soit 22 pour 17 sur le camp gagnant. Elle touche
        // `ceil(12 × 22 / 17) = 16` ; les 6 restants sont l'amorce que la
        // maison ne se reverse pas (doc/06-paris-et-cotes.md §4).
        self::assertSame(16, $snapshot->paidTokens);
    }

    private function snapshotOf(Duel $duel): MarketSnapshot
    {
        $snapshots = self::getContainer()->get(MarketLocatorInterface::class)
            ->snapshotsOfDuels($this->event(), [$duel->getId()->toRfc4122()]);

        self::assertArrayHasKey($duel->getId()->toRfc4122(), $snapshots);

        return $snapshots[$duel->getId()->toRfc4122()];
    }

    /** Le duel se joue jusqu'au bout ; c'est le camp A qui l'emporte. */
    private function settle(Duel $duel): void
    {
        $recordLeg = self::getContainer()->get(RecordLeg::class);

        while (!$duel->isDecided()) {
            $recordLeg($duel, $duel->getParticipantA(), null);
        }
    }

    private function settleInFavourOf(Duel $duel, string $participantId): void
    {
        $recordLeg = self::getContainer()->get(RecordLeg::class);
        $winner = $duel->getParticipantA()->getId()->toRfc4122() === $participantId
            ? $duel->getParticipantA()
            : $duel->getParticipantB();

        self::assertInstanceOf(Participant::class, $winner);

        while (!$duel->isDecided()) {
            $recordLeg($duel, $winner, null);
        }
    }

    private function betsOn(Duel $duel, string $nickname, int $amount): \App\Module\Betting\Entity\Bet
    {
        $market = self::getContainer()->get(MarketRepository::class)
            ->findOneBySubject(SubjectType::Duel, $duel->getId(), MarketKind::Winner);

        self::assertInstanceOf(Market::class, $market);

        return self::getContainer()->get(PlaceBet::class)(
            $this->participant($nickname),
            $market->getOutcomes()[0],
            $amount,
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

    private function jokerOf(Round $round): Duel
    {
        foreach ($round->getDuels() as $duel) {
            if ($duel->isJoker()) {
                return $duel;
            }
        }

        self::fail('Le tour n\'a pas de joker.');
    }

    private function publishARound(): Round
    {
        $event = $this->event();

        // La salle est au complet : le commissaire lance la partie, sans quoi
        // il n'y a ni tour ni marché (MVP-19b, #96).
        self::startTheGame($event);

        return self::getContainer()->get(PublishRound::class)(
            $event,
            self::getContainer()->get(GenerateRound::class)($event),
        );
    }

    private function event(): Event
    {
        $event = self::getContainer()->get(EventRepository::class)->findOneBy(['joinCode' => $this->code]);

        self::assertInstanceOf(Event::class, $event);

        return $event;
    }

    private function participant(string $nickname): Participant
    {
        $participant = self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Participant::class)
            ->findOneBy(['nicknameKey' => Nickname::fromString($nickname)->key]);

        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }

    private function joins(string $nickname, string $role = 'player'): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'nickname' => $nickname,
            'avatar' => Avatars::next(),
            'role' => $role,
        ]);
        $this->client->followRedirect();
    }
}
