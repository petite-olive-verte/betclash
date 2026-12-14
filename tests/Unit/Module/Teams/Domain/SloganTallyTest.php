<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Teams\Domain;

use App\Module\Teams\Domain\SloganBallots;
use App\Module\Teams\Domain\SloganTally;
use App\Module\Teams\Domain\TalliedSlogan;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le vote du slogan (#280), dépouillé sans base : 3 · 2 · 1, départage aux
 * premières places, puis aux deuxièmes.
 */
final class SloganTallyTest extends TestCase
{
    #[TestDox('Les points s\'additionnent : 3 pour une première place, 2 pour une deuxième, 1 pour une troisième')]
    public function testThePointsAddUp(): void
    {
        $ranking = SloganTally::rank([
            self::slogan('bleu', 1, [1, 2, 3]),
            self::slogan('rouge', 2, [1, 1, 2]),
            self::slogan('vert', 3, [3, 3, 3]),
        ]);

        self::assertSame(['rouge', 'bleu', 'vert'], self::teams($ranking));
        self::assertSame([8, 6, 3], \array_map(static fn (TalliedSlogan $slogan): int => $slogan->points, $ranking));
        self::assertSame([1, 2, 3], \array_map(static fn (TalliedSlogan $slogan): int => $slogan->rank, $ranking));
    }

    #[TestDox('À points égaux, le plus de premières places passe devant')]
    public function testOnEqualPointsTheFirstPlacesDecide(): void
    {
        // bleu : 3 + 1 + 1 = 5, une première ; rouge : 2 + 2 + 1 = 5, aucune.
        $ranking = SloganTally::rank([
            self::slogan('rouge', 1, [2, 2, 3]),
            self::slogan('bleu', 2, [1, 3, 3]),
        ]);

        self::assertSame(['bleu', 'rouge'], self::teams($ranking));
        self::assertSame([1, 2], \array_map(static fn (TalliedSlogan $slogan): int => $slogan->rank, $ranking));
    }

    #[TestDox('À points et premières places égaux, le plus de deuxièmes places passe devant')]
    public function testThenTheSecondPlacesDecide(): void
    {
        // jaune : 3 + 2 + 1 + 1 + 1 = 8 ; vert : 3 + 1 + 2 + 2 = 8 ; une première chacun, une deuxième contre deux.
        $ranking = SloganTally::rank([
            self::slogan('jaune', 1, [1, 2, 3, 3, 3]),
            self::slogan('vert', 2, [1, 3, 2, 2]),
        ]);

        self::assertSame(['vert', 'jaune'], self::teams($ranking));
    }

    #[TestDox('Deux slogans que rien ne sépare partagent leur rang, et le suivant le saute')]
    public function testATieSharesTheRank(): void
    {
        // Rouge arrive avant bleu, mais bleu a le meilleur rang d'équipe : à
        // égalité parfaite, c'est lui qui s'affiche en premier.
        $ranking = SloganTally::rank([
            self::slogan('vert', 3, [3]),
            self::slogan('rouge', 2, [2, 1]),
            self::slogan('bleu', 1, [1, 2]),
        ]);

        self::assertSame(['bleu', 'rouge', 'vert'], self::teams($ranking));
        self::assertSame([1, 1, 3], \array_map(static fn (TalliedSlogan $slogan): int => $slogan->rank, $ranking));
    }

    /**
     * @param list<int> $ranks
     */
    private static function slogan(string $team, int $seed, array $ranks): SloganBallots
    {
        return new SloganBallots($team, 'Équipe '.$team, $seed, 'Le slogan '.$team, $ranks);
    }

    /**
     * @param list<TalliedSlogan> $ranking
     *
     * @return list<string>
     */
    private static function teams(array $ranking): array
    {
        return \array_map(static fn (TalliedSlogan $slogan): string => $slogan->teamId, $ranking);
    }
}
