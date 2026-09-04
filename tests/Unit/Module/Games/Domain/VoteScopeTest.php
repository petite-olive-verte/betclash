<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Games\Domain;

use App\Module\Games\Domain\GameFormat;
use App\Module\Games\Domain\VoteScope;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * La portée d'un scrutin (MVP-23, doc/02-base-de-donnees.md §5).
 *
 * Elle est écrite dans les réglages de la phase de vote, et dit quels jeux du
 * catalogue sont soumis au vote.
 */
final class VoteScopeTest extends TestCase
{
    #[TestDox('Le scrutin du samedi soir porte sur les jeux de duel')]
    public function testTheSaturdayEveningBallotCarriesTheDuelGames(): void
    {
        $formats = VoteScope::ofPhase(['scope' => 'duel_games'])->formats();

        self::assertContains(GameFormat::Duel, $formats);
        self::assertContains(GameFormat::Both, $formats);
        self::assertNotContains(GameFormat::Team, $formats);
    }

    #[TestDox("Le scrutin du dimanche porte sur les jeux d'équipe")]
    public function testTheSundayBallotCarriesTheTeamGames(): void
    {
        $formats = VoteScope::ofPhase(['scope' => 'team_games'])->formats();

        self::assertContains(GameFormat::Team, $formats);
        self::assertContains(GameFormat::Both, $formats);
        self::assertNotContains(GameFormat::Duel, $formats);
    }

    #[TestDox('Sans portée déclarée, tout le catalogue est au vote : un scrutin qui refuse de s\'ouvrir serait pire')]
    public function testWithoutADeclaredScopeTheWholeCatalogueIsUpForVote(): void
    {
        self::assertSame(GameFormat::cases(), VoteScope::ofPhase([])->formats());
    }

    #[TestDox('Une portée que personne ne connaît est traitée comme une portée absente')]
    public function testAScopeNobodyKnowsIsTreatedAsAMissingOne(): void
    {
        self::assertSame(VoteScope::ofPhase([]), VoteScope::ofPhase(['scope' => 'jeux_du_lundi']));
    }
}
