<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Games\Service;

use App\Module\Duels\Domain\PlayerRoundRobin;
use App\Module\Games\Service\CatalogueReading;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Ce que le desk annonce avant le lancement (MVP-13c, #123).
 *
 * `CatalogueReading` recopie l'arithmétique du round-robin plutôt que de
 * l'importer : Games ne peut lire de Duels que ses évènements et ses contrats
 * (doc/01-architecture.md §3.4), et Duels est optionnel. La copie est donc
 * opposée ici à son original — un test, lui, n'a pas cette frontière à
 * respecter.
 */
final class CatalogueReadingTest extends TestCase
{
    #[TestDox('Les tours par jeu annoncés au desk sont ceux que le cercle déroule')]
    public function testTheRoundsPerGameAnnouncedAtTheDeskAreTheOnesTheCircleUnrolls(): void
    {
        foreach (\range(0, 24) as $players) {
            self::assertSame(
                PlayerRoundRobin::rounds($players),
                CatalogueReading::roundsPerGame($players),
                \sprintf('À %d joueurs, le desk n\'annonce pas les tours que le cercle déroule.', $players),
            );
        }
    }

    #[TestDox('Le total du samedi est le catalogue multiplié par les tours d\'un jeu')]
    public function testTheSaturdayTotalIsTheCatalogueTimesTheRoundsOfAGame(): void
    {
        // Le catalogue borne les jeux, pas les tours : huit jeux à dix joueurs
        // font soixante-douze tours, et « 8 jeux, donc 8 tours » était faux.
        self::assertSame(72, (new CatalogueReading(8, 10, 5, 9))->rounds());

        // Moins de deux joueurs : aucun tour, quel que soit le catalogue.
        self::assertSame(0, (new CatalogueReading(8, 1, 0, 0))->rounds());
    }
}
