<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Core\Domain;

use App\Module\Core\Domain\PlayerFocus;
use App\Module\Duels\Contract\PlayerDuel;
use App\Module\Duels\Domain\DuelStatus;
use App\Module\Teams\Contract\PlayerTeamMatch;
use App\Module\Teams\Domain\TeamMatchStatus;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Ce qui prend la tête du téléphone (MVP-22).
 *
 * L'écran du joueur ne porte **qu'une** carte de tête : le routeur d'onglets
 * composés de doc/04-flow-utilisateurs.md §3.2 est coupé du MVP
 * (doc/13-tickets.md §1), et deux cartes côte à côte diraient au joueur de
 * regarder deux choses à la fois.
 *
 * Le dimanche, le match d'équipe la prend. Ce qu'il chasse, c'est le verdict
 * du duel de la veille — que `DuelFocus` garde faute de tour publié. Un duel
 * annoncé ou en cours, lui, garde sa place : c'est le cas d'un duel rejoué
 * après annulation, et il est plus urgent que le match qu'on regarde.
 *
 * Pure : elle ne lit que ce que les deux modules ont déjà rendu.
 */
final class PlayerFocusTest extends TestCase
{
    #[TestDox('Sans match du dimanche, le duel garde la tête de l\'écran')]
    public function testWithoutASundayMatchTheDuelKeepsTheHeadOfTheScreen(): void
    {
        self::assertTrue(PlayerFocus::keepsDuel(self::duel(DuelStatus::Settled), null));
    }

    #[TestDox('Le match du dimanche chasse le verdict du duel de la veille')]
    public function testTheSundayMatchDrivesOutYesterdaysVerdict(): void
    {
        self::assertFalse(PlayerFocus::keepsDuel(self::duel(DuelStatus::Settled), self::match()));
    }

    #[TestDox('Le match du dimanche chasse aussi l\'exempt de la veille')]
    public function testTheSundayMatchAlsoDrivesOutYesterdaysBye(): void
    {
        self::assertFalse(PlayerFocus::keepsDuel(self::duel(DuelStatus::Bye), self::match()));
    }

    #[TestDox('Un duel rejoué le dimanche garde sa carte')]
    public function testADuelReplayedOnSundayKeepsItsCard(): void
    {
        self::assertTrue(PlayerFocus::keepsDuel(self::duel(DuelStatus::Announced), self::match()));
        self::assertTrue(PlayerFocus::keepsDuel(self::duel(DuelStatus::Running), self::match()));
    }

    #[TestDox("Sans duel, il n'y a pas de carte à garder")]
    public function testWithoutADuelThereIsNoCardToKeep(): void
    {
        self::assertFalse(PlayerFocus::keepsDuel(null, null));
        self::assertFalse(PlayerFocus::keepsDuel(null, self::match()));
    }

    private static function duel(DuelStatus $status): PlayerDuel
    {
        return new PlayerDuel($status, 3, 'renard', 'Bob', 'panda', 'Palet', 'Terrain 2', 2, 1, 2, true, 3, 10);
    }

    private static function match(): PlayerTeamMatch
    {
        return new PlayerTeamMatch(
            'match-1',
            TeamMatchStatus::Announced,
            1,
            true,
            'Équipe Alice',
            'Équipe Bob',
            0,
            0,
            2,
            'Molkky',
            false,
        );
    }
}
