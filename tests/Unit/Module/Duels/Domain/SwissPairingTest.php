<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Duels\Domain;

use App\Module\Duels\Domain\Exception\InvalidPairingInput;
use App\Module\Duels\Domain\Exception\PairingImpossible;
use App\Module\Duels\Domain\PairedDuel;
use App\Module\Duels\Domain\PairingInput;
use App\Module\Duels\Domain\Relaxation;
use App\Module\Duels\Domain\Standing;
use App\Module\Duels\Domain\SwissPairing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * L'appariement suisse à double contrainte (doc/08-appariement-suisse.md) :
 * niveau proche, jamais le même adversaire, jamais le même jeu, capacité des
 * terrains respectée — ou relaxation déclarée.
 */
final class SwissPairingTest extends TestCase
{
    #[TestDox('Un tour apparie tout le monde, chacun une seule fois')]
    public function testARoundPairsEveryoneExactlyOnce(): void
    {
        $pairing = SwissPairing::pair(new PairingInput(self::standings(8), self::catalogue(4)));

        self::assertCount(4, $pairing->duels);
        self::assertNull($pairing->bye);
        self::assertSame(self::players(8), self::pairedPlayers($pairing->duels));
    }

    #[TestDox('Sans contrainte à relâcher, le tour ne signale rien')]
    public function testARoundWithNothingToRelaxWarnsAboutNothing(): void
    {
        $pairing = SwissPairing::pair(new PairingInput(self::standings(8), self::catalogue(4)));

        self::assertTrue($pairing->isClean());
        self::assertSame([], $pairing->warnings);
        self::assertSame([], $pairing->relaxationCounts());
    }

    #[TestDox('Un effectif impair donne un bye au dernier du classement')]
    public function testAnOddFieldGivesAByeToTheLastOfTheStandings(): void
    {
        $standings = [
            new Standing('alice', 12),
            new Standing('bob', 9),
            new Standing('chloe', 6),
            new Standing('david', 3),
            new Standing('eva', 0),
        ];

        $pairing = SwissPairing::pair(new PairingInput($standings, self::catalogue(4)));

        self::assertSame('eva', $pairing->bye);
        self::assertCount(2, $pairing->duels);
        self::assertNull($pairing->duelOf('eva'));
    }

    #[TestDox('Le bye saute celui qui en a déjà eu un')]
    public function testTheByeSkipsWhoeverAlreadyHadOne(): void
    {
        $standings = [
            new Standing('alice', 12),
            new Standing('bob', 9),
            new Standing('chloe', 6),
            new Standing('david', 3),
            new Standing('eva', 0),
        ];

        $pairing = SwissPairing::pair(new PairingInput($standings, self::catalogue(4), pastByes: ['eva']));

        self::assertSame('david', $pairing->bye);
    }

    #[TestDox('Un second bye pour tout le monde est dit, jamais silencieux')]
    public function testASecondByeForEveryoneIsAnnouncedRatherThanSilent(): void
    {
        $standings = [new Standing('alice', 4), new Standing('bob', 4), new Standing('chloe', 0)];

        $pairing = SwissPairing::pair(new PairingInput(
            $standings,
            self::catalogue(4),
            pastByes: ['alice', 'bob', 'chloe'],
        ));

        self::assertSame('chloe', $pairing->bye);
        self::assertFalse($pairing->isClean());
        self::assertStringContainsString('second', $pairing->warnings[0]);
    }

    #[TestDox('Le classement guide l\'appariement : les voisins de rang se rencontrent')]
    public function testTheStandingsDriveThePairing(): void
    {
        $standings = [
            new Standing('alice', 12),
            new Standing('bob', 9),
            new Standing('chloe', 6),
            new Standing('david', 3),
        ];

        $pairing = SwissPairing::pair(new PairingInput($standings, self::catalogue(4)));

        self::assertSame([['alice', 'bob'], ['chloe', 'david']], \array_map(
            static fn (PairedDuel $duel): array => [$duel->a, $duel->b],
            $pairing->duels,
        ));
    }

    #[TestDox('Un jeu ne prend pas plus de duels qu\'il n\'a de terrains')]
    public function testAGameTakesNoMoreDuelsThanItHasTables(): void
    {
        $pairing = SwissPairing::pair(new PairingInput(self::standings(12), ['g01' => 2, 'g02' => 2, 'g03' => 2]));

        $usage = [];
        foreach ($pairing->duels as $duel) {
            $usage[$duel->gameId] = ($usage[$duel->gameId] ?? 0) + 1;
        }

        \ksort($usage);

        self::assertCount(6, $pairing->duels);
        self::assertSame(['g01' => 2, 'g02' => 2, 'g03' => 2], $usage);
    }

    #[TestDox('Les terrains d\'un jeu sont numérotés de un à sa capacité')]
    public function testTheTablesOfAGameAreNumberedFromOneToItsCapacity(): void
    {
        $pairing = SwissPairing::pair(new PairingInput(self::standings(12), ['g01' => 2, 'g02' => 2, 'g03' => 2]));

        $tables = [];
        foreach ($pairing->duels as $duel) {
            $tables[$duel->gameId][] = $duel->table;
        }

        foreach ($tables as $numbers) {
            \sort($numbers);
            self::assertSame([1, 2], $numbers);
        }
    }

    #[TestDox('Les duels se répartissent sur les jeux les moins occupés')]
    public function testDuelsSpreadOverTheLeastBusyGames(): void
    {
        $pairing = SwissPairing::pair(new PairingInput(self::standings(8), self::catalogue(4, 4)));

        self::assertSame([1, 1, 1, 1], \array_map(static fn (PairedDuel $duel): int => $duel->table, $pairing->duels));
        self::assertCount(4, \array_unique(\array_map(static fn (PairedDuel $duel): string => $duel->gameId, $pairing->duels)));
    }

    #[TestDox('Un adversaire déjà rencontré est évité')]
    public function testAnAlreadyMetOpponentIsAvoided(): void
    {
        $standings = [
            new Standing('alice', 4),
            new Standing('bob', 4),
            new Standing('chloe', 0),
            new Standing('david', 0),
        ];

        $pairing = SwissPairing::pair(new PairingInput(
            $standings,
            self::catalogue(4),
            pastOpponents: ['alice' => ['bob'], 'bob' => ['alice'], 'chloe' => ['david'], 'david' => ['chloe']],
        ));

        foreach ($pairing->duels as $duel) {
            self::assertFalse($duel->isRematch());
        }
        self::assertTrue($pairing->isClean());
    }

    #[TestDox('Un jeu déjà joué par l\'un des deux est évité')]
    public function testAGameAlreadyPlayedByEitherPlayerIsAvoided(): void
    {
        $pairing = SwissPairing::pair(new PairingInput(
            self::standings(4),
            self::catalogue(4),
            pastGames: ['p01' => ['g01', 'g02'], 'p02' => ['g03'], 'p03' => ['g01'], 'p04' => ['g02']],
        ));

        foreach ($pairing->duels as $duel) {
            self::assertSame([], $duel->relaxations);
        }
    }

    #[TestDox('Un catalogue trop court fait relâcher le jeu, et le dit')]
    public function testATooShortCatalogueRelaxesTheGameAndSaysSo(): void
    {
        // Deux joueurs, deux jeux, les deux déjà joués par l'un d'eux : il faut
        // relâcher le premier cran, mais pas le rematch.
        $pairing = SwissPairing::pair(new PairingInput(
            [new Standing('alice', 4), new Standing('bob', 0)],
            ['g01' => 1, 'g02' => 1],
            pastGames: ['alice' => ['g01', 'g02']],
        ));

        self::assertCount(1, $pairing->duels);
        self::assertTrue($pairing->duels[0]->has(Relaxation::GamePlayedByOne));
        self::assertFalse($pairing->duels[0]->isRematch());
        self::assertSame(['1 duel sur un jeu déjà joué par l\'un des deux'], $pairing->warnings);
    }

    #[TestDox('Le jeu déjà joué par les deux ne vient qu\'après celui joué par un seul')]
    public function testTheGamePlayedByBothOnlyComesAfterTheOnePlayedByOne(): void
    {
        $pairing = SwissPairing::pair(new PairingInput(
            [new Standing('alice', 4), new Standing('bob', 0)],
            ['g01' => 1],
            pastGames: ['alice' => ['g01'], 'bob' => ['g01']],
        ));

        self::assertTrue($pairing->duels[0]->has(Relaxation::GamePlayedByBoth));
        self::assertSame(['1 duel sur un jeu déjà joué par les deux'], $pairing->warnings);
    }

    #[TestDox('Un rematch est le dernier recours, et il est marqué')]
    public function testARematchIsTheLastResortAndItIsFlagged(): void
    {
        $pairing = SwissPairing::pair(new PairingInput(
            [new Standing('alice', 4), new Standing('bob', 0)],
            ['g01' => 1],
            pastOpponents: ['alice' => ['bob'], 'bob' => ['alice']],
        ));

        self::assertTrue($pairing->duels[0]->isRematch());
        self::assertSame(['1 duel entre joueurs qui se sont déjà rencontrés'], $pairing->warnings);
    }

    #[TestDox('Moins de terrains que de duels : l\'échec est explicite')]
    public function testFewerTablesThanDuelsFailsLoudly(): void
    {
        $this->expectException(PairingImpossible::class);
        $this->expectExceptionMessage('il en manque 2');

        SwissPairing::pair(new PairingInput(self::standings(8), ['g01' => 1, 'g02' => 1]));
    }

    #[TestDox('Le même seed rend le même tour')]
    public function testTheSameSeedYieldsTheSameRound(): void
    {
        $first = SwissPairing::pair(new PairingInput(self::standings(24), self::catalogue(8, 2), seed: 4242));
        $second = SwissPairing::pair(new PairingInput(self::standings(24), self::catalogue(8, 2), seed: 4242));

        self::assertEquals($first, $second);
    }

    #[TestDox('Deux seeds différents ne rendent pas le même tour')]
    public function testTwoDifferentSeedsDoNotYieldTheSameRound(): void
    {
        $first = SwissPairing::pair(new PairingInput(self::standings(24), self::catalogue(8, 2), seed: 1));
        $second = SwissPairing::pair(new PairingInput(self::standings(24), self::catalogue(8, 2), seed: 2));

        self::assertNotEquals($first, $second);
    }

    #[TestDox('Un classement qui nomme deux fois le même joueur est refusé')]
    public function testStandingsNamingTheSamePlayerTwiceAreRefused(): void
    {
        $this->expectException(InvalidPairingInput::class);

        new PairingInput([new Standing('alice'), new Standing('alice')], self::catalogue(2));
    }

    #[TestDox('Un catalogue vide est refusé')]
    public function testAnEmptyCatalogueIsRefused(): void
    {
        $this->expectException(InvalidPairingInput::class);

        new PairingInput(self::standings(4), []);
    }

    #[TestDox('Un jeu sans terrain est refusé')]
    public function testAGameWithoutATableIsRefused(): void
    {
        $this->expectException(InvalidPairingInput::class);

        new PairingInput(self::standings(4), ['g01' => 0]);
    }

    #[TestDox('Quarante joueurs sont appariés en moins de 200 ms')]
    public function testFortyPlayersArePairedInUnderTwoHundredMilliseconds(): void
    {
        $input = new PairingInput(self::standings(40), self::catalogue(8, 3), seed: 7);

        $started = \hrtime(true);
        $pairing = SwissPairing::pair($input);
        $elapsedMs = (\hrtime(true) - $started) / 1_000_000;

        self::assertCount(20, $pairing->duels);
        self::assertLessThan(200.0, $elapsedMs);
    }

    /** @return list<Standing> */
    private static function standings(int $count): array
    {
        return \array_map(static fn (string $id): Standing => new Standing($id), self::players($count));
    }

    /** @return list<string> */
    private static function players(int $count): array
    {
        $players = [];
        for ($i = 1; $i <= $count; ++$i) {
            $players[] = \sprintf('p%02d', $i);
        }

        return $players;
    }

    /** @return array<string, int> */
    private static function catalogue(int $games, int $tables = 4): array
    {
        $catalogue = [];
        for ($i = 1; $i <= $games; ++$i) {
            $catalogue[\sprintf('g%02d', $i)] = $tables;
        }

        return $catalogue;
    }

    /**
     * @param list<PairedDuel> $duels
     *
     * @return list<string>
     */
    private static function pairedPlayers(array $duels): array
    {
        $players = [];
        foreach ($duels as $duel) {
            $players[] = $duel->a;
            $players[] = $duel->b;
        }
        \sort($players);

        return $players;
    }
}
