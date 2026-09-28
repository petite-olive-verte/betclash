<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Duels\Domain;

use App\Module\Duels\Domain\Exception\InvalidPairingInput;
use App\Module\Duels\Domain\PairedDuel;
use App\Module\Duels\Domain\Pairing;
use App\Module\Duels\Domain\PlayerRoundRobin;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le round-robin d'un jeu, joueur par joueur, calculé sans base (MVP-13c, #123).
 *
 * Comme pour les équipes du dimanche, ce qui se vérifie ici n'est pas seulement
 * « chacun affronte tous les autres » : c'est la **méthode du cercle**, celle
 * qui fait jouer à intervalles réguliers. Le cercle est déroulé à la main dans
 * le premier test, parce qu'un produit croisé naïf passerait « chaque paire une
 * fois » en enchaînant trois duels au premier joueur.
 */
final class PlayerRoundRobinTest extends TestCase
{
    #[TestDox('Quatre joueurs se rencontrent en trois tours de deux duels, dans l\'ordre du cercle')]
    public function testFourPlayersMeetInThreeRoundsOfTwoDuels(): void
    {
        // La méthode du cercle, déroulée à la main sur [A, B, C, D] : on fige A,
        // on apparie les extrémités vers le centre, puis les autres tournent
        // d'un cran.
        self::assertSame(
            [
                [['A', 'D'], ['B', 'C']],
                [['A', 'C'], ['D', 'B']],
                [['A', 'B'], ['C', 'D']],
            ],
            self::pairs(PlayerRoundRobin::of(['A', 'B', 'C', 'D'])),
        );
    }

    #[TestDox('Un effectif impair donne un joker par tour, et un par joueur')]
    public function testAnOddFieldGivesOneJokerPerRoundAndOnePerPlayer(): void
    {
        // Trois joueurs : le cercle en compte quatre avec la place vide, donc
        // trois tours. La place vide ne repose personne — elle donne un joker,
        // et c'est la divergence voulue avec le round-robin des équipes.
        self::assertSame(
            [
                [['A', null], ['B', 'C']],
                [['A', 'C'], ['B', null]],
                [['A', 'B'], ['C', null]],
            ],
            self::pairs(PlayerRoundRobin::of(['A', 'B', 'C'])),
        );
    }

    #[TestDox('Le tour que le desk publie se tire du cercle à son rang')]
    public function testTheRoundTheDeskPublishesIsTakenFromTheCircleAtItsRank(): void
    {
        // Le desk publie un tour à la fois : le rang est le nombre de tours déjà
        // publiés sur ce jeu.
        self::assertSame(
            [['A', 'C'], ['D', 'B']],
            self::pairs([PlayerRoundRobin::round(['A', 'B', 'C', 'D'], 1)])[0],
        );
    }

    #[TestDox('Une paire déjà rencontrée sur ce jeu est déclarée, jamais silencieuse')]
    public function testAPairAlreadyMetOnThisGameIsDeclaredRatherThanSilent(): void
    {
        // Le cercle garantit une paire une fois — à effectif constant. Après un
        // forfait, le cercle change et une paire peut revenir : le duel le porte
        // et l'aperçu le dit (doc/08-appariement-suisse.md §4).
        $round = PlayerRoundRobin::round(['A', 'B', 'C', 'D'], 1, ['A' => ['C'], 'C' => ['A']]);

        self::assertTrue($round->duels[0]->isRematch());
        self::assertFalse($round->duels[1]->isRematch());
        self::assertFalse($round->isClean());
        self::assertSame(['rematch' => 1], $round->relaxationCounts());
        self::assertSame(['1 duel entre joueurs qui se sont déjà rencontrés'], $round->warnings);
    }

    #[TestDox('À neuf joueurs, chacun joue chaque tour, chaque paire une fois, chacun un joker')]
    public function testNinePlayersAllPlayEveryRoundEveryPairOnceAndOneJokerEach(): void
    {
        $field = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I'];
        $rounds = PlayerRoundRobin::of($field);

        self::assertCount(9, $rounds);

        $met = [];
        $jokers = [];

        foreach ($rounds as $index => $round) {
            $served = [];
            $positions = [];

            foreach ($round->duels as $duel) {
                $served[] = $duel->a;
                $positions[] = $duel->position;

                if ($duel->isJoker()) {
                    $jokers[] = $duel->a;

                    continue;
                }

                \assert(null !== $duel->b);
                $served[] = $duel->b;
                $pair = [$duel->a, $duel->b];
                \sort($pair);
                $met[] = \implode('–', $pair);
            }

            \sort($served);
            self::assertSame($field, $served, \sprintf('Tour %d : tout le monde n\'est pas servi, ou l\'est deux fois.', $index + 1));
            self::assertSame([1, 2, 3, 4, 5], $positions, \sprintf('Tour %d : la file n\'est pas numérotée de 1 à n.', $index + 1));
        }

        // Neuf joueurs : 9 × 8 / 2 paires, et pas une de plus.
        self::assertCount(36, $met);
        self::assertSame($met, \array_values(\array_unique($met)));

        // Un joker par tour, donc un par joueur : personne ne se repose deux
        // fois, et personne n'est oublié.
        \sort($jokers);
        self::assertSame($field, $jokers);
    }

    #[TestDox('À deux joueurs, un tour et un duel ; en dessous, aucun tour')]
    public function testTwoPlayersGiveOneRoundAndOneDuelAndFewerGiveNone(): void
    {
        self::assertSame([[['A', 'B']]], self::pairs(PlayerRoundRobin::of(['A', 'B'])));

        // Un joueur seul n'affronte personne, pas même un joker : il n'y a rien
        // à jouer, donc rien à publier.
        self::assertSame([], PlayerRoundRobin::of(['A']));
        self::assertSame([], PlayerRoundRobin::of([]));
    }

    #[TestDox('Même effectif, même ordre : même round-robin')]
    public function testTheSameFieldInTheSameOrderGivesTheSameRoundRobin(): void
    {
        // Il n'y a ni seed ni tirage : le commissaire qui recharge sa page ne
        // voit pas les duels changer sous ses yeux.
        $field = ['A', 'B', 'C', 'D', 'E'];

        self::assertSame(self::pairs(PlayerRoundRobin::of($field)), self::pairs(PlayerRoundRobin::of($field)));

        // Et l'ordre d'arrivée pilote seul : un autre ordre donne un autre
        // cercle, ce qui est exactement ce qui rend le premier reproductible.
        self::assertNotSame(
            self::pairs(PlayerRoundRobin::of($field)),
            self::pairs(PlayerRoundRobin::of(['B', 'A', 'C', 'D', 'E'])),
        );
    }

    #[TestDox('Le nombre de tours d\'un jeu se compte sans dérouler le cercle')]
    public function testTheNumberOfRoundsOfAGameIsCountedWithoutUnrollingTheCircle(): void
    {
        // Ce que le desk annonce avant de générer : N−1 tours à effectif pair,
        // N à effectif impair — la place vide en ajoute un.
        self::assertSame(0, PlayerRoundRobin::rounds(0));
        self::assertSame(0, PlayerRoundRobin::rounds(1));
        self::assertSame(1, PlayerRoundRobin::rounds(2));
        self::assertSame(3, PlayerRoundRobin::rounds(3));
        self::assertSame(3, PlayerRoundRobin::rounds(4));
        self::assertSame(9, PlayerRoundRobin::rounds(9));

        // Et c'est bien le même nombre que le cercle déroulé.
        self::assertCount(PlayerRoundRobin::rounds(7), PlayerRoundRobin::of(['A', 'B', 'C', 'D', 'E', 'F', 'G']));
    }

    #[TestDox('Un tour qui sort du round-robin est refusé')]
    public function testARoundBeyondTheRoundRobinIsRefused(): void
    {
        $this->expectException(InvalidPairingInput::class);
        $this->expectExceptionMessage('il n\'y a pas de tour 2');

        PlayerRoundRobin::round(['A', 'B'], 1);
    }

    #[TestDox('Un effectif qui nomme deux fois le même joueur est refusé')]
    public function testAFieldNamingTheSamePlayerTwiceIsRefused(): void
    {
        $this->expectException(InvalidPairingInput::class);
        $this->expectExceptionMessage('deux fois');

        PlayerRoundRobin::of(['A', 'B', 'A']);
    }

    /**
     * @param list<Pairing> $rounds
     *
     * @return list<list<array{string, ?string}>>
     */
    private static function pairs(array $rounds): array
    {
        return \array_map(
            static fn (Pairing $round): array => \array_map(
                static fn (PairedDuel $duel): array => [$duel->a, $duel->b],
                $round->duels,
            ),
            $rounds,
        );
    }
}
