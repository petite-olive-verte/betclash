<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Module\Betting\Contract\RankedBettor;
use App\Module\Duels\Contract\RankedPlayer;
use App\Module\Teams\Contract\RankedTeam;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * Le classement projeté (#235, artboard « Maître · Classement »).
 *
 * Le gabarit est rendu seul, avec des lignes construites à la main : ce qu'on
 * observe est l'écran. Le chemin de la partie au mur est tenu par
 * `MasterScreenTest` et `DeskTeamMatchTest`.
 */
final class RankingWallTest extends KernelTestCase
{
    #[TestDox('Chaque joueur porte sa tendance : les places gagnées, perdues, ou un tiret')]
    public function testEachPlayerCarriesItsTrend(): void
    {
        $wall = $this->wall([
            $this->player('Alice', 1, 16, previousRank: null),
            $this->player('Bob', 2, 15, previousRank: 4),
            $this->player('Zoé', 3, 14, previousRank: 2),
        ]);

        self::assertSame(
            ['—', '↑2 places gagnées', '↓1 place perdue'],
            $wall->filter('#master-ranking .master-rank__trend')->each(static fn (Crawler $node): string => $node->text()),
        );
    }

    #[TestDox("Seul l'individuel a sa pilule tant que les autres classements sont vides")]
    public function testOnlyTheIndividualHasItsPillWhileTheOthersAreEmpty(): void
    {
        $wall = $this->wall([$this->player('Alice', 1, 16)]);

        self::assertSame(['Individuel'], $wall->filter('.master-pill')->each(static fn (Crawler $node): string => $node->text()));
        self::assertCount(1, $wall->filter('.master-ranking'));
    }

    #[TestDox("Un classement qui a des lignes gagne sa pilule, et attend son tour derrière l'individuel")]
    public function testARankingWithRowsEarnsItsPillAndWaitsBehindTheIndividual(): void
    {
        $wall = $this->wall(
            [$this->player('Alice', 1, 16)],
            teams: [new RankedTeam('a', 'Équipe Alice', 1, 9, 3, 0, 5)],
            bettors: [new RankedBettor('z', 'Zoé', 'renard', 1, 126), new RankedBettor('l', 'Léa', 'hibou', 2, -10)],
        );

        self::assertSame(['Individuel', 'Équipes', 'Parieurs'], $wall->filter('.master-pill')->each(static fn (Crawler $node): string => $node->text()));
        self::assertCount(1, $wall->filter('.master-pill--on'));
        self::assertSame('Individuel', $wall->filter('.master-pill--on')->text());

        // Un seul classement à la fois : l'individuel est visible, les autres
        // attendent que le mur tourne.
        self::assertNull($wall->filter('#master-ranking')->attr('hidden'));
        self::assertNotNull($wall->filter('#master-ranking-teams')->attr('hidden'));
        self::assertNotNull($wall->filter('#master-ranking-bettors')->attr('hidden'));
        self::assertCount(0, $wall->filter('#master-ranking-creators'));

        self::assertSame(['+126 jetons', '−10 jetons'], $wall->filter('#master-ranking-bettors .master-rank__points')->each(static fn (Crawler $node): string => $node->text()));
    }

    #[TestDox('« Les 10 premiers sur 23 » reste avec le classement individuel')]
    public function testTheTopTenNoticeStaysWithTheIndividualRanking(): void
    {
        $wall = $this->wall([$this->player('Alice', 1, 16)], total: 23);

        self::assertSame('Les 10 premiers sur 23', $wall->filter('#master-ranking .master-grid__meta')->text());
    }

    private function player(string $nickname, int $rank, int $points, ?int $previousRank = null): RankedPlayer
    {
        return new RankedPlayer(\strtolower($nickname), $nickname, 'renard', $rank, $points, 0, 0, 0, 0, previousRank: $previousRank);
    }

    /**
     * @param list<RankedPlayer> $rows
     * @param list<RankedTeam>   $teams
     * @param list<RankedBettor> $bettors
     */
    private function wall(array $rows, array $teams = [], array $bettors = [], int $total = 1): Crawler
    {
        self::bootKernel();

        return new Crawler(self::getContainer()->get(Environment::class)->render('master/_ranking.html.twig', [
            'rows' => $rows,
            'total' => $total,
            'shown' => 10,
            'teams' => $teams,
            'bettors' => $bettors,
            'creators' => [],
            // Le mur d'une Olympiade : avec des duels (#298).
            'playsDuels' => true,
        ]));
    }
}
