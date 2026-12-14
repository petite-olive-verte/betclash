<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Organizer\Domain;

use App\Module\Organizer\Domain\RulesForm;
use App\Tests\Support\UsesTheEditionRules;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Les points d'une victoire d'équipe, aux Jeux de Noël Lyve (#298) : un seul
 * nombre, que prend chaque score gagnant du barème des matchs ; une défaite
 * ne rapporte rien.
 */
final class RulesFormScoringTest extends TestCase
{
    use UsesTheEditionRules;

    #[TestDox('Les points d\'une victoire s\'écrivent sur chaque score gagnant, et une défaite ne rapporte rien')]
    public function testTheWinPointsGoToEveryWinningScore(): void
    {
        $rules = RulesForm::scoring(self::theEditionRules(), ['team_win_points' => '5']);

        self::assertSame(['3-0' => 5, '3-1' => 5, '3-2' => 5, '2-3' => 0, '1-3' => 0, '0-3' => 0], $rules->teams->points);
        self::assertSame(5, $rules->teams->pointsForAWin());
    }

    #[TestDox('Sans ce champ, le barème des matchs reste ligne par ligne')]
    public function testWithoutTheFieldTheScaleStaysLineByLine(): void
    {
        $rules = RulesForm::scoring(self::theEditionRules(), ['team_points' => ['3-1' => '2']]);

        self::assertSame(['3-0' => 4, '3-1' => 2, '3-2' => 3, '2-3' => 1, '1-3' => 1, '0-3' => 0], $rules->teams->points);
    }
}
