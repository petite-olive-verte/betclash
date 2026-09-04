<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Games\Domain;

use App\Module\Games\Domain\GameBallots;
use App\Module\Games\Domain\TalliedGame;
use App\Module\Games\Domain\VoteTally;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le dépouillement d'un scrutin (MVP-23, doc/03-flow-partie.md §7).
 *
 * Chaque bulletin donne 3, 2 ou 1 point selon le rang. L'égalité se départage
 * au nombre de premières places, puis de deuxièmes, puis au nom du jeu — ce
 * dernier cran remplace l'arbitrage du commissaire, que le MVP n'outille pas.
 */
final class VoteTallyTest extends TestCase
{
    #[TestDox('Le jeu qui totalise le plus de points est élu')]
    public function testTheGameWithTheMostPointsIsElected(): void
    {
        $elected = VoteTally::elected([
            new GameBallots('molkky', 'Mölkky', [1, 2]),
            new GameBallots('curling', 'Curling de table', [1, 1]),
        ]);

        self::assertInstanceOf(TalliedGame::class, $elected);
        self::assertSame('curling', $elected->gameId);
        self::assertSame(6, $elected->points);
    }

    #[TestDox('À égalité de points, le plus de premières places passe devant')]
    public function testAtEqualPointsTheMostFirstPlacesComesFirst(): void
    {
        $elected = VoteTally::elected([
            // Trois deuxièmes places : 6 points, aucune première.
            new GameBallots('molkky', 'Mölkky', [2, 2, 2]),
            // Deux premières places : 6 points aussi.
            new GameBallots('curling', 'Curling de table', [1, 1]),
        ]);

        self::assertSame('curling', $elected?->gameId);
    }

    #[TestDox('À premières places égales, le plus de deuxièmes places passe devant')]
    public function testAtEqualFirstPlacesTheMostSecondPlacesComesFirst(): void
    {
        $elected = VoteTally::elected([
            new GameBallots('molkky', 'Mölkky', [1, 3, 3]),
            new GameBallots('curling', 'Curling de table', [1, 2]),
        ]);

        // Cinq points chacun, une première place chacun ; le curling a une
        // deuxième place, le mölkky aucune.
        self::assertSame('curling', $elected?->gameId);
    }

    #[TestDox('Une égalité parfaite se tranche au nom du jeu, sans arbitrage')]
    public function testAPerfectTieIsBrokenByTheGameName(): void
    {
        $elected = VoteTally::elected([
            new GameBallots('molkky', 'Mölkky', [1]),
            new GameBallots('anneaux', "Lancer d'anneaux", [1]),
        ]);

        self::assertSame('anneaux', $elected?->gameId);
    }

    #[TestDox('Une urne vide n\'élit personne : le premier de l\'alphabet ne gagne pas par défaut')]
    public function testAnEmptyBallotBoxElectsNobody(): void
    {
        $elected = VoteTally::elected([
            new GameBallots('anneaux', "Lancer d'anneaux", []),
            new GameBallots('molkky', 'Mölkky', []),
        ]);

        self::assertNull($elected);
    }

    #[TestDox('Un jeu sans une voix ne peut pas être élu devant un jeu voté')]
    public function testAGameWithoutAVoiceCannotBeElectedAheadOfAVotedOne(): void
    {
        // « Lancer d'anneaux » passerait devant au départage alphabétique :
        // c'est bien le total qui commande, et pas le nom.
        $elected = VoteTally::elected([
            new GameBallots('molkky', 'Mölkky', [3]),
            new GameBallots('anneaux', "Lancer d'anneaux", []),
        ]);

        self::assertInstanceOf(TalliedGame::class, $elected);
        self::assertSame('molkky', $elected->gameId);
        self::assertSame(1, $elected->points);
    }
}
