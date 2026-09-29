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
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Domain\ParticipantStatus;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Event\ParticipantJoined;
use App\Module\Core\Service\WithdrawParticipant;
use App\Module\Duels\Contract\RankingReaderInterface;
use App\Module\Duels\Domain\DuelStatus;
use App\Module\Duels\Domain\PairedDuel;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Service\GenerateRound;
use App\Module\Duels\Service\PublishRound;
use App\Module\Duels\Service\RecordLeg;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Le forfait d'un joueur (MVP-19). Il rentre chez lui : il ne joue plus, ne
 * mise plus, et ses duels en suspens n'attendent plus personne.
 *
 * Ce qu'il **garde** compte autant : ses points, ses jetons et son historique
 * (`Participant::withdraw()`). C'est pour ça qu'on regarde le classement après
 * coup, et pas seulement le statut de sa ligne.
 */
final class WithdrawParticipantTest extends KernelTestCase
{
    use StartsTheGame;

    private Event $event;

    /** @var array<string, Participant> */
    private array $players = [];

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

        foreach (['Alice', 'Bob', 'Chloé', 'David'] as $nickname) {
            $this->players[$nickname] = $this->player($nickname);
        }

        // La salle est au complet : le commissaire lance la partie, sans quoi
        // il n'y a ni tour ni marché (MVP-19b, #96).
        self::startTheGame($this->event);
    }

    #[TestDox('Un joueur en forfait quitte l\'appariement')]
    public function testAWithdrawnPlayerLeavesThePairing(): void
    {
        $this->withdraws('Bob');

        self::assertSame(ParticipantStatus::Withdrawn, $this->players['Bob']->getStatus());

        // Le tour suivant se compose sans lui : trois joueurs, donc un joker,
        // qui prend sa place dans la file plutôt que de reposer quelqu'un
        // (#123).
        $preview = self::getContainer()->get(GenerateRound::class)($this->event);

        self::assertCount(2, $preview->pairing->duels);
        self::assertSame([true, false], \array_map(
            static fn (PairedDuel $duel): bool => $duel->isJoker(),
            $preview->pairing->duels,
        ));
    }

    #[TestDox('Le forfait annule les duels du joueur, avec le motif qui le dit')]
    public function testTheWithdrawalCancelsThePlayersDuelsWithTheReasonThatSaysSo(): void
    {
        $round = $this->publishARound();
        $duel = $this->duelOf($round, 'Bob');

        $this->withdraws('Bob');

        self::assertSame(DuelStatus::Cancelled, $duel->getStatus());
        self::assertStringContainsString('Forfait de Bob', (string) $duel->getCancelReason());
    }

    #[TestDox('Le forfait du porteur du joker annule aussi le duel qu\'il tenait')]
    public function testTheWithdrawalOfTheJokerHolderAlsoCancelsTheDuelTheyHeld(): void
    {
        // Un cinquième joueur : l'effectif devient impair, donc le tour porte un
        // duel joker. Les quatre du décor ne suffisent pas.
        $this->players['Ève'] = $this->player('Ève');

        $round = $this->publishARound();
        $joker = $this->jokerOf($round);

        $holder = $joker->getJoker();
        self::assertInstanceOf(Participant::class, $holder);

        // Le porteur du joker est un des deux camps du duel : son forfait
        // l'emporte comme n'importe quel autre, et aucun joker n'est refabriqué
        // (#135, récit 19).
        $this->withdraws($holder->getNickname());

        self::assertSame(DuelStatus::Cancelled, $joker->getStatus());
        self::assertStringContainsString(
            \sprintf('Forfait de %s', $holder->getNickname()),
            (string) $joker->getCancelReason(),
        );
    }

    #[TestDox('Les parieurs du duel abandonné sont remboursés')]
    public function testTheBettorsOfTheAbandonedDuelAreRefunded(): void
    {
        $round = $this->publishARound();
        $duel = $this->duelOf($round, 'Bob');
        $bettor = $this->bettorOutside($duel);

        $before = $this->balance($bettor);
        $this->bets($duel, $bettor, 20);
        self::assertSame($before - 20, $this->balance($bettor));

        $this->withdraws('Bob');

        self::assertSame($before, $this->balance($bettor));
        self::assertSame(MarketStatus::Voided, $this->marketOf($duel)?->getStatus());
    }

    #[TestDox('Abandonner à égalité ne donne la victoire à personne')]
    public function testAbandoningWhileLevelGivesTheWinToNobody(): void
    {
        $round = $this->publishARound();
        $duel = $this->duelOf($round, 'Bob');

        $recordLeg = self::getContainer()->get(RecordLeg::class);
        $recordLeg($duel, $duel->getParticipantA(), $duel->getParticipantA());

        $this->withdraws('Bob');

        self::assertSame(DuelStatus::Cancelled, $duel->getStatus());
        self::assertNull($duel->getWinner());
        self::assertSame([0, 0], [$duel->getPointsA(), $duel->getPointsB()]);
    }

    #[TestDox('Un joueur en forfait garde sa place au classement, avec ses points')]
    public function testAWithdrawnPlayerKeepsHisPlaceInTheRankingWithHisPoints(): void
    {
        $round = $this->publishARound();
        $duel = $this->duelOf($round, 'Bob');
        $recordLeg = self::getContainer()->get(RecordLeg::class);
        $recordLeg($duel, $this->players['Bob'], $this->players['Bob']);
        $recordLeg($duel, $this->players['Bob'], $this->players['Bob']);
        $recordLeg($duel, $this->players['Bob'], $this->players['Bob']);

        $this->withdraws('Bob');

        $rows = self::getContainer()->get(RankingReaderInterface::class)->individual($this->event);
        $bob = $this->rowOf($rows, 'Bob');

        self::assertNotNull($bob);
        self::assertSame(4, $bob->points);
    }

    #[TestDox('Un joueur parti sans avoir réglé un seul duel reste au classement, derrière')]
    public function testAPlayerGoneWithoutASingleSettledDuelStaysInTheRankingBehind(): void
    {
        // Tour 1 : un seul verdict, qui suffit à donner une ligne de cache aux
        // quatre joueurs — y compris à ceux du duel qu'on ne règle pas.
        $first = $this->publishARound();
        $pending = $this->duelWithout($first, $this->settles($this->duelOfIndex($first, 0)));

        // De ces deux-là, on fait partir le mieux classé : il n'aura jamais de
        // duel réglé à son nom, et il quitte l'appariement.
        $leaving = $this->betterRankedOf($pending);
        $this->withdraws($leaving);

        // Tour 2, sans lui. Les trois qui restent marquent.
        $this->settles($this->duelOfIndex($this->publishARound(), 0));

        $rows = self::getContainer()->get(RankingReaderInterface::class)->individual($this->event);
        $absent = $this->rowOf($rows, $leaving);

        // Il garde sa place et ses points — il ne disparaît pas du classement.
        self::assertNotNull($absent);
        self::assertSame(0, $absent->points);

        // Et il ne passe devant personne : n'avoir aucun duel réglé, c'est
        // n'avoir aucun point, donc être derrière tous ceux qui en ont.
        foreach ($rows as $row) {
            if ($row->points > $absent->points) {
                self::assertLessThan($absent->rank, $row->rank, \sprintf(
                    '%s a %d points et se retrouve derrière %s, qui n\'en a aucun.',
                    $row->nickname,
                    $row->points,
                    $absent->nickname,
                ));
            }
        }

        // Surtout, sa ligne a été **rejouée** avec les autres, et non laissée
        // telle qu'elle était la veille. Un rang ne se partage qu'entre ex
        // æquo — même points, même départage (`IndividualRanking::ranked()`).
        // Une ligne figée, elle, vient s'asseoir sur le rang d'un joueur qui a
        // continué à jouer, sans rien avoir en commun avec lui.
        $this->assertNoFrozenLine($rows);
    }

    #[TestDox('La ligne du forfaitaire recule quand son ex æquo se met à marquer')]
    public function testTheWithdrawnPlayersRowFallsBackWhenHisEqualStartsScoring(): void
    {
        // Tour 1 : un verdict. Les deux joueurs du duel qu'on ne règle pas
        // restent à zéro, donc parfaitement ex æquo.
        $first = $this->publishARound();
        $pending = $this->duelWithout($first, $this->settles($this->duelOfIndex($first, 0)));

        $leaving = $this->betterRankedOf($pending);
        $staying = $this->otherOf($pending, $leaving);

        $this->withdraws($leaving);

        // On joue jusqu'à ce que celui qui était son ex æquo gagne un duel : à
        // trois, les jokers tournent, il n'entre pas forcément en piste au tour
        // suivant. La ligne du forfaitaire, elle, date de la veille — si
        // personne ne la rejoue, elle reste assise sur le rang que l'autre
        // vient de gagner.
        $this->playsUntilVictory($staying);

        $rows = self::getContainer()->get(RankingReaderInterface::class)->individual($this->event);
        $absent = $this->rowOf($rows, $leaving);
        $scorer = $this->rowOf($rows, $staying);

        self::assertNotNull($absent);
        self::assertNotNull($scorer);
        self::assertGreaterThan(0, $scorer->points, 'Le scénario veut que celui qui reste ait marqué.');

        self::assertLessThan($absent->rank, $scorer->rank, \sprintf(
            '%s a %d points et ne passe pas devant %s, qui n\'en a aucun : sa ligne est figée.',
            $scorer->nickname,
            $scorer->points,
            $absent->nickname,
        ));

        // Et sa ligne a bien été rejouée avec les autres : elle ne vient pas
        // s'asseoir sur le rang d'un joueur qui a continué à jouer.
        $this->assertNoFrozenLine($rows);
    }

    /** Publie et règle des tours jusqu'à ce que le joueur nommé gagne un duel. */
    private function playsUntilVictory(string $nickname): void
    {
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            foreach ($this->publishARound()->getDuels() as $duel) {
                if ($duel->isJoker()) {
                    continue;
                }

                $winner = $duel->opposes($this->players[$nickname])
                    ? $nickname
                    : $duel->getParticipantA()->getNickname();

                $this->settlesInFavourOf($duel, $winner);

                if ($winner === $nickname) {
                    return;
                }
            }
        }

        self::fail(\sprintf('%s n\'a jamais eu de duel à gagner.', $nickname));
    }

    /** L'autre joueur de ce duel — qui en compte deux, n'étant pas un joker. */
    private function otherOf(Duel $duel, string $nickname): string
    {
        $opponent = $duel->getParticipantB();
        self::assertNotNull($opponent, 'Ce duel est un joker : il n\'a pas de second joueur.');

        return $duel->getParticipantA()->getNickname() === $nickname
            ? $opponent->getNickname()
            : $duel->getParticipantA()->getNickname();
    }

    /** Trois manches au joueur nommé : il gagne le duel (#134). */
    private function settlesInFavourOf(Duel $duel, string $nickname): void
    {
        $winner = $this->players[$nickname];
        $recordLeg = self::getContainer()->get(RecordLeg::class);
        $recordLeg($duel, $winner, $winner);
        $recordLeg($duel, $winner, $winner);
        $recordLeg($duel, $winner, $winner);
    }

    /**
     * Deux joueurs ne partagent un rang que s'ils sont réellement à égalité.
     *
     * @param list<\App\Module\Duels\Contract\RankedPlayer> $rows
     */
    private function assertNoFrozenLine(array $rows): void
    {
        foreach ($rows as $row) {
            foreach ($rows as $other) {
                if ($row->participantId === $other->participantId || $row->rank !== $other->rank) {
                    continue;
                }

                self::assertSame(
                    [$row->points, $row->wins, $row->losses, $row->legsDiff, $row->buchholz],
                    [$other->points, $other->wins, $other->losses, $other->legsDiff, $other->buchholz],
                    \sprintf(
                        '%s et %s partagent le rang %d sans être à égalité : une des deux lignes est figée.',
                        $row->nickname,
                        $other->nickname,
                        $row->rank,
                    ),
                );
            }
        }
    }

    /**
     * Deux manches au joueur A : le duel est réglé, sans détour par le desk.
     * Rend le pseudo du vainqueur, dont on se sert pour désigner l'autre duel.
     */
    private function settles(Duel $duel): string
    {
        $recordLeg = self::getContainer()->get(RecordLeg::class);
        $recordLeg($duel, $duel->getParticipantA(), $duel->getParticipantA());
        $recordLeg($duel, $duel->getParticipantA(), $duel->getParticipantA());
        $recordLeg($duel, $duel->getParticipantA(), $duel->getParticipantA());

        return $duel->getParticipantA()->getNickname();
    }

    private function duelOfIndex(Round $round, int $index): Duel
    {
        $played = \array_values(\array_filter($round->getDuels(), static fn (Duel $duel): bool => !$duel->isJoker()));

        self::assertArrayHasKey($index, $played);

        return $played[$index];
    }

    /** Des deux joueurs de ce duel, celui qui est devant au classement. */
    private function betterRankedOf(Duel $duel): string
    {
        $rows = self::getContainer()->get(RankingReaderInterface::class)->individual($this->event);

        foreach ($rows as $row) {
            if ($duel->opposes($this->players[$row->nickname])) {
                return $row->nickname;
            }
        }

        self::fail('Aucun joueur de ce duel n\'est au classement.');
    }

    /**
     * @param list<\App\Module\Duels\Contract\RankedPlayer> $rows
     */
    private function rowOf(array $rows, string $nickname): ?\App\Module\Duels\Contract\RankedPlayer
    {
        foreach ($rows as $row) {
            if ($row->nickname === $nickname) {
                return $row;
            }
        }

        return null;
    }

    private function withdraws(string $nickname): void
    {
        self::getContainer()->get(WithdrawParticipant::class)($this->players[$nickname]);
    }

    private function publishARound(): Round
    {
        return self::getContainer()->get(PublishRound::class)(
            $this->event,
            self::getContainer()->get(GenerateRound::class)($this->event),
        );
    }

    /** Le duel joker du tour : celui dont un camp tient le joker (#135). */
    private function jokerOf(Round $round): Duel
    {
        foreach ($round->getDuels() as $duel) {
            if ($duel->isJoker()) {
                return $duel;
            }
        }

        self::fail('Ce tour n\'a pas de duel joker.');
    }

    private function duelOf(Round $round, string $nickname): Duel
    {
        foreach ($round->getDuels() as $duel) {
            if (!$duel->isJoker() && $duel->opposes($this->players[$nickname])) {
                return $duel;
            }
        }

        self::fail(\sprintf('%s n\'a pas de duel joué dans ce tour.', $nickname));
    }

    private function duelWithout(Round $round, string $nickname): Duel
    {
        foreach ($round->getDuels() as $duel) {
            if (!$duel->isJoker() && !$duel->opposes($this->players[$nickname])) {
                return $duel;
            }
        }

        self::fail(\sprintf('Tous les duels du tour opposent %s.', $nickname));
    }

    private function bettorOutside(Duel $duel): Participant
    {
        foreach ($this->players as $player) {
            if (!$duel->opposes($player)) {
                return $player;
            }
        }

        self::fail('Tous les joueurs sont dans ce duel.');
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
}
