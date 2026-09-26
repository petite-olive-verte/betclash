<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Duels\Domain;

use App\Module\Duels\Domain\Exception\InvalidPairingInput;
use App\Module\Duels\Domain\PairedDuel;
use App\Module\Duels\Domain\PairingInput;
use App\Module\Duels\Domain\Standing;
use App\Module\Duels\Domain\SwissPairing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * L'appariement suisse (doc/08-appariement-suisse.md) : niveau proche, jamais
 * le même adversaire, un bye au plus par joueur — ou relaxation déclarée.
 *
 * Depuis MVP-13b (#99), l'appariement ne choisit **que les adversaires** : le
 * jeu est celui du tour, choisi par le desk. Ce qu'il pose en plus, c'est
 * l'ordre de passage des duels sur le terrain.
 */
final class SwissPairingTest extends TestCase
{
    #[TestDox('Un tour apparie tout le monde, chacun une seule fois')]
    public function testARoundPairsEveryoneExactlyOnce(): void
    {
        $pairing = SwissPairing::pair(new PairingInput(self::standings(8)));

        self::assertCount(4, $pairing->duels);
        self::assertNull($pairing->bye);
        self::assertSame(self::players(8), self::pairedPlayers($pairing->duels));
    }

    #[TestDox('Les duels d\'un tour passent dans l\'ordre, numérotés de un à n')]
    public function testTheDuelsOfARoundAreNumberedFromOneToN(): void
    {
        $pairing = SwissPairing::pair(new PairingInput(self::standings(8)));

        self::assertSame([1, 2, 3, 4], \array_map(static fn (PairedDuel $duel): int => $duel->position, $pairing->duels));
    }

    #[TestDox('Sans contrainte à relâcher, le tour ne signale rien')]
    public function testARoundWithNothingToRelaxWarnsAboutNothing(): void
    {
        $pairing = SwissPairing::pair(new PairingInput(self::standings(8)));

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

        $pairing = SwissPairing::pair(new PairingInput($standings));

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

        $pairing = SwissPairing::pair(new PairingInput($standings, pastByes: ['eva']));

        self::assertSame('david', $pairing->bye);
    }

    #[TestDox('Un second bye pour tout le monde est dit, jamais silencieux')]
    public function testASecondByeForEveryoneIsAnnouncedRatherThanSilent(): void
    {
        $standings = [new Standing('alice', 4), new Standing('bob', 4), new Standing('chloe', 0)];

        $pairing = SwissPairing::pair(new PairingInput($standings, pastByes: ['alice', 'bob', 'chloe']));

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

        $pairing = SwissPairing::pair(new PairingInput($standings));

        self::assertSame([['alice', 'bob'], ['chloe', 'david']], \array_map(
            static fn (PairedDuel $duel): array => [$duel->a, $duel->b],
            $pairing->duels,
        ));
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
            pastOpponents: ['alice' => ['bob'], 'bob' => ['alice'], 'chloe' => ['david'], 'david' => ['chloe']],
        ));

        foreach ($pairing->duels as $duel) {
            self::assertFalse($duel->isRematch());
        }
        self::assertTrue($pairing->isClean());
    }

    #[TestDox('Un rematch est le dernier recours, et il est marqué')]
    public function testARematchIsTheLastResortAndItIsFlagged(): void
    {
        $pairing = SwissPairing::pair(new PairingInput(
            [new Standing('alice', 4), new Standing('bob', 0)],
            pastOpponents: ['alice' => ['bob'], 'bob' => ['alice']],
        ));

        self::assertTrue($pairing->duels[0]->isRematch());
        self::assertSame(['1 duel entre joueurs qui se sont déjà rencontrés'], $pairing->warnings);
    }

    #[TestDox('Le même seed rend le même tour')]
    public function testTheSameSeedYieldsTheSameRound(): void
    {
        $first = SwissPairing::pair(new PairingInput(self::standings(24), seed: 4242));
        $second = SwissPairing::pair(new PairingInput(self::standings(24), seed: 4242));

        self::assertEquals($first, $second);
    }

    #[TestDox('Deux seeds différents ne rendent pas le même tour')]
    public function testTwoDifferentSeedsDoNotYieldTheSameRound(): void
    {
        $first = SwissPairing::pair(new PairingInput(self::standings(24), seed: 1));
        $second = SwissPairing::pair(new PairingInput(self::standings(24), seed: 2));

        self::assertNotEquals($first, $second);
    }

    #[TestDox('Un classement qui nomme deux fois le même joueur est refusé')]
    public function testStandingsNamingTheSamePlayerTwiceAreRefused(): void
    {
        $this->expectException(InvalidPairingInput::class);

        new PairingInput([new Standing('alice'), new Standing('alice')]);
    }

    #[TestDox('Quarante joueurs sont appariés en moins de 200 ms')]
    public function testFortyPlayersArePairedInUnderTwoHundredMilliseconds(): void
    {
        $input = new PairingInput(self::standings(40), seed: 7);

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
