<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Duels\Domain;

use App\Module\Duels\Domain\Exception\InvalidPairingInput;
use App\Module\Duels\Domain\JokerDraw;
use App\Module\Duels\Domain\PairedDuel;
use App\Module\Duels\Domain\Pairing;
use App\Module\Duels\Domain\PlayerRoundRobin;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * La rotation des adversaires, joueur par joueur, calculée sans base
 * (MVP-13c #123, MVP-13d #133).
 *
 * Comme pour les équipes du dimanche, ce qui se vérifie ici n'est pas seulement
 * « chacun affronte tous les autres » : c'est la **méthode du cercle**, celle
 * qui fait jouer à intervalles réguliers. Le cercle est déroulé à la main dans
 * le premier test, parce qu'un produit croisé naïf passerait « chaque paire une
 * fois » en enchaînant trois duels au premier joueur.
 *
 * Le cran avance d'un jeu au suivant, et le catalogue peut dépasser le cercle :
 * il **boucle** alors, et ce qu'il répète — une paire, un joker — se déclare.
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

    #[TestDox('Un effectif impair laisse une place vide par tour, et une par joueur')]
    public function testAnOddFieldLeavesOneEmptySeatPerRoundAndOnePerPlayer(): void
    {
        // Trois joueurs : le cercle en compte quatre avec la place vide, donc
        // trois tours. La place vide ne repose personne — c'est la divergence
        // voulue avec le round-robin des équipes — et `round()` la pourvoit en
        // nommant un joker (#135).
        self::assertSame(
            [
                [['A', null], ['B', 'C']],
                [['A', 'C'], ['B', null]],
                [['A', 'B'], ['C', null]],
            ],
            self::pairs(PlayerRoundRobin::of(['A', 'B', 'C'])),
        );
    }

    #[TestDox('À effectif impair, le tour nomme un joueur pour tenir le joker')]
    public function testAnOddFieldNamesAPlayerToHoldTheJoker(): void
    {
        // Le cercle laisse A sans adversaire au premier tour ; la place vide
        // n'en reste plus une, elle est pourvue par un joueur de la partie
        // (#135). Sans tirage fourni, c'est le premier candidat.
        $round = PlayerRoundRobin::round(['A', 'B', 'C'], 0);
        $joker = $round->duels[0];

        self::assertTrue($joker->isJoker());
        self::assertSame('A', $joker->a);
        self::assertSame('B', $joker->b);
        self::assertSame('B', $joker->joker);
    }

    #[TestDox('Le tour que le desk publie se tire du cercle à son rang')]
    public function testTheRoundTheDeskPublishesIsTakenFromTheCircleAtItsRank(): void
    {
        // Le desk publie un tour à la fois : le rang est le nombre de tours déjà
        // publiés sur toute la partie (#133).
        self::assertSame(
            [['A', 'C'], ['D', 'B']],
            self::pairs([PlayerRoundRobin::round(['A', 'B', 'C', 'D'], 1)])[0],
        );
    }

    #[TestDox('Une paire déjà rencontrée dans la partie est déclarée, jamais silencieuse')]
    public function testAPairAlreadyMetInTheGameIsDeclaredRatherThanSilent(): void
    {
        // Le cercle garantit une paire une fois — à effectif constant, et tant
        // que le catalogue ne le dépasse pas. Après un forfait, le cercle change
        // et une paire peut revenir : le duel le porte et l'aperçu le dit
        // (doc/08-appariement-suisse.md §4).
        $round = PlayerRoundRobin::round(['A', 'B', 'C', 'D'], 1, ['A' => ['C'], 'C' => ['A']]);

        self::assertTrue($round->duels[0]->isRematch());
        self::assertFalse($round->duels[1]->isRematch());
        self::assertFalse($round->isClean());
        self::assertSame(['rematch' => 1], $round->relaxationCounts());
        self::assertSame(['1 duel entre joueurs qui se sont déjà rencontrés'], $round->warnings);
    }

    #[TestDox('Le joker revient d\'abord à qui l\'a le moins tenu')]
    public function testTheJokerGoesFirstToWhoeverHeldItLeast(): void
    {
        // A est seul ce tour-ci, donc exclu. B et C ont tenu un joker, D et E
        // aucun : la charge la plus légère passe devant l'ordre d'arrivée.
        $round = PlayerRoundRobin::round(['A', 'B', 'C', 'D', 'E'], 0, [], ['B', 'B', 'C']);

        self::assertSame('D', $round->duels[0]->joker);
    }

    #[TestDox('À charge égale, le joker est un joueur que le joueur seul n\'a pas encore affronté')]
    public function testAtEqualLoadTheJokerIsSomeoneTheLonePlayerHasNotMet(): void
    {
        // Personne n'a tenu de joker : c'est l'adversaire neuf qui départage, et
        // A a déjà rencontré B, C et D.
        $round = PlayerRoundRobin::round(
            ['A', 'B', 'C', 'D', 'E'],
            0,
            ['A' => ['B', 'C', 'D'], 'B' => ['A'], 'C' => ['A'], 'D' => ['A']],
        );

        self::assertSame('E', $round->duels[0]->joker);
    }

    #[TestDox('À égalité encore, le tirage au sort départage les seuls candidats restants')]
    public function testAtEqualLoadAndEqualNoveltyTheDrawDecidesBetweenTheRemainingCandidates(): void
    {
        // Le tirage garde ce qu'on lui a soumis : c'est la seule façon de voir
        // que les trois premiers critères ont bien réduit la liste avant lui.
        $draw = new class implements JokerDraw {
            /** @var list<string> */
            public array $seen = [];

            public function pick(array $candidates): string
            {
                $this->seen = $candidates;

                return $candidates[\count($candidates) - 1];
            }
        };

        // B et C ont tenu un joker, A est seul : restent D et E, que rien ne
        // départage. Le tirage ne voit qu'eux.
        $round = PlayerRoundRobin::round(['A', 'B', 'C', 'D', 'E'], 0, [], ['B', 'C'], $draw);

        self::assertSame(['D', 'E'], $draw->seen);
        self::assertSame('E', $round->duels[0]->joker);
    }

    #[TestDox('Un joueur qui reprend le joker est déclaré, jamais silencieux')]
    public function testAPlayerTakingTheJokerAgainIsDeclaredRatherThanSilent(): void
    {
        // La reprise se compte sur celui qui **tient** le joker (#135). A est
        // seul ce tour-ci, donc exclu ; B et C l'ont déjà tenu une fois chacun,
        // et celui qu'on nomme le reprend forcément.
        $round = PlayerRoundRobin::round(['A', 'B', 'C'], 0, [], ['B', 'C']);

        self::assertTrue($round->duels[0]->isJoker());
        self::assertSame(['repeated_joker' => 1], $round->relaxationCounts());
        self::assertSame(['1 joueur reprend le joker'], $round->warnings);
    }

    #[TestDox('Un premier joker ne relâche rien')]
    public function testAFirstJokerRelaxesNothing(): void
    {
        // B a déjà tenu, C non : la charge la plus légère l'emporte, et C ne
        // reprend rien.
        $round = PlayerRoundRobin::round(['A', 'B', 'C'], 0, [], ['B']);

        self::assertTrue($round->duels[0]->isJoker());
        self::assertTrue($round->isClean());
        self::assertSame([], $round->relaxationCounts());
    }

    #[TestDox('À neuf joueurs, chacun joue chaque tour, chaque paire une fois, chacun une place vide')]
    public function testNinePlayersAllPlayEveryRoundEveryPairOnceAndOneEmptySeatEach(): void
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

                if (null === $duel->b) {
                    $jokers[] = $duel->a;

                    continue;
                }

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

        // Une place vide par tour, donc une par joueur : personne ne se retrouve
        // deux fois sans adversaire, et personne n'est oublié.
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

    #[TestDox('La longueur du cercle se compte sans le dérouler')]
    public function testTheLengthOfTheCircleIsCountedWithoutUnrollingIt(): void
    {
        // Le nombre de jeux au bout duquel chacun a affronté tous les autres,
        // et celui au-delà duquel la rotation boucle : N−1 tours à effectif
        // pair, N à effectif impair — la place vide en ajoute un.
        self::assertSame(0, PlayerRoundRobin::circleLength(0));
        self::assertSame(0, PlayerRoundRobin::circleLength(1));
        self::assertSame(1, PlayerRoundRobin::circleLength(2));
        self::assertSame(3, PlayerRoundRobin::circleLength(3));
        self::assertSame(3, PlayerRoundRobin::circleLength(4));
        self::assertSame(9, PlayerRoundRobin::circleLength(9));

        // Et c'est bien le même nombre que le cercle déroulé.
        self::assertCount(PlayerRoundRobin::circleLength(7), PlayerRoundRobin::of(['A', 'B', 'C', 'D', 'E', 'F', 'G']));
    }

    #[TestDox('Quand le catalogue dépasse le cercle, la rotation boucle')]
    public function testWhenTheCatalogueOutlastsTheCircleTheRotationWraps(): void
    {
        // Quatre joueurs : le cercle compte trois tours, et le catalogue en
        // compte huit. Le quatrième jeu rejoue donc l'appariement du premier —
        // la revanche est permise par la règle, et c'est `$pastOpponents` qui
        // la déclare (#133).
        $field = ['A', 'B', 'C', 'D'];

        self::assertSame(
            self::pairs([PlayerRoundRobin::round($field, 0)]),
            self::pairs([PlayerRoundRobin::round($field, 3)]),
        );

        self::assertSame(
            self::pairs([PlayerRoundRobin::round($field, 1)]),
            self::pairs([PlayerRoundRobin::round($field, 7)]),
        );

        // Et le tour bouclé ne passe pas en silence : l'histoire de la partie
        // dit que ces paires se sont déjà rencontrées, donc chaque duel porte
        // sa revanche et le commissaire la lit.
        $met = [];

        foreach (PlayerRoundRobin::round($field, 0)->duels as $duel) {
            \assert(null !== $duel->b);
            $met[$duel->a][] = $duel->b;
            $met[$duel->b][] = $duel->a;
        }

        $wrapped = PlayerRoundRobin::round($field, 3, $met);

        self::assertSame(['rematch' => 2], $wrapped->relaxationCounts());
        self::assertSame(['2 duels entre joueurs qui se sont déjà rencontrés'], $wrapped->warnings);
    }

    #[TestDox('Un rang négatif est refusé')]
    public function testANegativeRankIsRefused(): void
    {
        $this->expectException(InvalidPairingInput::class);
        $this->expectExceptionMessage('avant le premier');

        PlayerRoundRobin::round(['A', 'B'], -1);
    }

    #[TestDox('Un effectif trop court est refusé plutôt que bouclé')]
    public function testAFieldTooShortIsRefusedRatherThanWrapped(): void
    {
        // Sous deux joueurs, le cercle est vide : il n'y a pas de tour où
        // boucler, et le refus vaut mieux qu'une division par zéro.
        $this->expectException(InvalidPairingInput::class);
        $this->expectExceptionMessage('au moins deux joueurs');

        PlayerRoundRobin::round(['A'], 0);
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
