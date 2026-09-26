<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Module\Core\Entity\Event;
use App\Module\Duels\Service\UnplayedGames;
use App\Module\Games\Contract\CatalogueEntry;

/**
 * De quoi générer un tour depuis MVP-13b (#99) : un tour se joue à **un** jeu,
 * que le desk choisit, donc tout appel à `GenerateRound` doit en nommer un.
 *
 * Les tests qui ne s'intéressent pas au choix prennent le premier jeu qui reste
 * — celui que le formulaire du desk proposerait par défaut. Ceux qui
 * s'intéressent au choix, eux, nomment leur jeu : c'est `RoundTest` et
 * `DeskRoundTest`.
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
