<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Games\Service;

use App\Module\Games\Service\CatalogueReading;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Ce que le desk annonce avant le lancement (MVP-13d, #133).
 *
 * Le catalogue borne les jeux **et** les tours : un jeu donne un seul tour, et
 * la rotation avance d'un jeu au suivant. Il n'y a donc plus d'arithmétique de
 * round-robin à recopier de Duels — la frontière inter-module (doc/01 §3.4) ne
 * coûte plus rien ici.
 */
final class CatalogueReadingTest extends TestCase
{
    #[TestDox('Le samedi compte autant de tours que le catalogue compte de jeux de duel')]
    public function testSaturdayHasAsManyRoundsAsTheCatalogueHasDuelGames(): void
    {
        // Huit jeux, dix joueurs : huit tours de cinq duels. « 8 jeux, donc
        // 72 tours » était la lecture de #123, et la règle voulue en donne 8.
        self::assertSame(8, (new CatalogueReading(8, 10, 5))->rounds());
    }

    #[TestDox('Sous deux joueurs, le catalogue ne promet aucun tour')]
    public function testUnderTwoPlayersTheCataloguePromisesNoRound(): void
    {
        // Un joueur seul n'affronte personne, pas même un joker : le desk ne
        // promet pas des tours qui ne se joueront pas.
        self::assertSame(0, (new CatalogueReading(8, 1, 0))->rounds());
        self::assertSame(0, (new CatalogueReading(8, 0, 0))->rounds());
    }

    #[TestDox('L\'effectif impair porte un duel joker, compté avec les autres')]
    public function testAnOddFieldCarriesAJokerDuelCountedWithTheOthers(): void
    {
        // À cinq joueurs, le tour porte trois duels — deux paires du cercle et
        // le duel joker, qui compte comme les autres depuis #135.
        self::assertTrue((new CatalogueReading(8, 5, 3))->hasJoker());
        self::assertFalse((new CatalogueReading(8, 4, 2))->hasJoker());
        self::assertFalse((new CatalogueReading(8, 1, 0))->hasJoker());
    }
}
