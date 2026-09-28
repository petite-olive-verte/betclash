<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Module\Core\Entity\Event;
use App\Module\Duels\Service\UnplayedGames;
use App\Module\Games\Contract\CatalogueEntry;

/**
 * De quoi nommer le jeu d'un tour quand le test s'intéresse au choix
 * (MVP-13b #99, MVP-13c #123).
 *
 * Depuis #123, `GenerateRound` sait se passer de jeu : sans lui, il continue le
 * round-robin en cours, ou ouvre le premier jeu qui reste. Les tests qui ne
 * regardent pas le catalogue l'appellent donc les mains vides. Ceux qui
 * regardent lequel est joué, et ce que le desk refuse, nomment leur jeu : c'est
 * `RoundTest` et `DeskRoundTest`.
 */
trait ChoosesTheGameOfTheRound
{
    /** Le jeu du prochain tour : le premier de la liste des jeux à jouer. */
    protected static function nextGame(Event $event): CatalogueEntry
    {
        $games = self::unplayedGames($event);

        self::assertNotSame([], $games, 'Plus aucun jeu à jouer : le tour ne peut pas se générer.');

        return $games[0];
    }

    protected static function nextGameId(Event $event): string
    {
        return self::nextGame($event)->id->toRfc4122();
    }

    /** @return list<CatalogueEntry> */
    protected static function unplayedGames(Event $event): array
    {
        return self::getContainer()->get(UnplayedGames::class)->of($event);
    }
}
