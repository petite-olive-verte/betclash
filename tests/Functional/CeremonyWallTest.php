<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Module\Titles\Contract\DecoratedTitle;
use App\Module\Titles\Domain\TitleStanding;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * Ce que le mur montre d'un titre sous les projecteurs (#227, artboards
 * « Maître · Cérémonie, équipe championne » et « meilleur créateur »).
 *
 * Le gabarit est rendu seul, avec des titres construits à la main : ce qu'on
 * observe ici est l'écran, pas le calcul — `CeremonyTitlesTest` tient le
 * calcul, `DeskCeremonyTest` le chemin du desk au mur.
 */
final class CeremonyWallTest extends KernelTestCase
{
    #[TestDox("L'équipe championne monte entière sur la marche, capitaine nommé, bilan dessous")]
    public function testTheChampionTeamStandsWholeOnTheStepCaptainNamedRecordBelow(): void
    {
        $wall = $this->wall(new DecoratedTitle('t2', 'team_champion', 'Équipe championne', 2, true, [
            new TitleStanding(1, 'Équipe Alice', '9 points', teamId: 'a', members: [
                ['name' => 'Alice', 'avatar' => 'renard', 'captain' => true],
                ['name' => 'Malo', 'avatar' => 'hibou', 'captain' => false],
                ['name' => 'Noé', 'avatar' => 'renard', 'captain' => false],
            ], record: '3 matchs gagnés sur 3'),
            new TitleStanding(2, 'Équipe Zoé', '7 points', teamId: 'z'),
            new TitleStanding(3, 'Équipe Karim', '6 points', teamId: 'k'),
            new TitleStanding(4, 'Équipe Lina', '2 points', teamId: 'l'),
        ]));

        self::assertSame('Équipe Alice', $wall->filter('.master-champion-team__name')->text());
        self::assertSame(['Alice', 'Malo', 'Noé'], $wall->filter('.master-champion-team__nickname')->each(static fn (Crawler $node): string => $node->text()));
        self::assertCount(1, $wall->filter('.master-champion-team__tag'));
        self::assertStringContainsString('Alice', $wall->filter('.master-champion-team__member--captain')->text());
        self::assertSame('9 points · 3 matchs gagnés sur 3', $wall->filter('.master-champion-team__record')->text());
        self::assertSame('2e Équipe Zoé · 7 points — 3e Équipe Karim · 6 points', $wall->filter('.master-ceremony__runners')->text());
        self::assertCount(0, $wall->filter('.master-ceremony__podium'));
    }

    #[TestDox('Le meilleur créateur est montré avec son jeu et ses points de vote')]
    public function testTheBestCreatorIsShownWithTheGameAndTheVotePoints(): void
    {
        $wall = $this->wall(new DecoratedTitle('t4', 'best_creator', 'Meilleur créateur', 4, true, [
            new TitleStanding(1, 'Zoé', '18 points de vote', 'z', avatar: 'renard', game: 'Curling de table'),
            new TitleStanding(2, 'Malo', '14 points de vote', 'm', avatar: 'hibou', game: 'Mölkky'),
        ]));

        self::assertSame('Zoé', $wall->filter('.master-creator__name')->text());
        self::assertSame('Curling de table', $wall->filter('.master-creator__title')->text());
        self::assertSame('18 points de vote', $wall->filter('.master-creator__votes')->text());
        self::assertSame('2e Malo · Mölkky · 14 points de vote', $wall->filter('.master-ceremony__runners')->text());
    }

    #[TestDox('Un titre décerné a sa fête : rayons, confettis et trophée, tous muets pour un lecteur d\'écran')]
    public function testAnAwardedTitleHasItsCelebrationSilentForScreenReaders(): void
    {
        $wall = $this->wall(new DecoratedTitle('t1', 'duel_champion', 'Champion des duels', 1, true, [
            new TitleStanding(1, 'Alice', '16 points', 'a', avatar: 'renard'),
        ]));

        foreach (['.master-ceremony__rays', '.master-ceremony__confetti', '.master-ceremony__trophy'] as $decor) {
            self::assertSame('true', $wall->filter($decor)->attr('aria-hidden'), $decor);
        }

        self::assertCount(1, $wall->filter('.master-ceremony__trophy svg'));
        // Les trois autres titres gardent leur liste.
        self::assertCount(1, $wall->filter('.master-ceremony__standing'));
    }

    #[TestDox("Un titre non décerné n'a pas de fête")]
    public function testATitleNotAwardedHasNoCelebration(): void
    {
        $wall = $this->wall(new DecoratedTitle('t4', 'best_creator', 'Meilleur créateur', 4, true, []));

        self::assertCount(0, $wall->filter('.master-ceremony__rays, .master-ceremony__confetti, .master-ceremony__trophy'));
        self::assertStringContainsString('Non décerné', $wall->filter('.master-ceremony__empty')->text());
    }

    #[TestDox('Une équipe figée avant les écrans de victoire, sans ses joueurs, garde la liste')]
    public function testATeamFrozenBeforeTheVictoryScreensKeepsTheList(): void
    {
        $wall = $this->wall(new DecoratedTitle('t2', 'team_champion', 'Équipe championne', 2, true, [
            new TitleStanding(1, 'Équipe Alice', '9 points', teamId: 'a'),
        ]));

        self::assertCount(0, $wall->filter('.master-champion-team'));
        self::assertCount(1, $wall->filter('.master-ceremony__standing'));
    }

    #[TestDox('Le champion absolu se révèle en tableau : une ligne par trophée, une colonne par joueur, le total en pied')]
    public function testTheAbsoluteChampionIsRevealedAsATableOneRowPerTrophyOneColumnPerPlayerTotalBelow(): void
    {
        $wall = $this->wall($this->absolute([
            $this->column(1, 'Alice', 'a', 6, [[2, '14 pts'], [1, '9 pts'], [2, '+120 jetons'], [1, '8 pts de vote']]),
            $this->column(2, 'Bob', 'b', 8, [[1, '16 pts'], [2, '5 pts'], [1, '+180 jetons'], [4, null]]),
            $this->column(3, 'Chloé', 'c', 10, [[3, '10 pts'], [3, null], [3, '-20 jetons'], [1, '8 pts de vote']]),
        ]));

        self::assertCount(0, $wall->filter('.master-ceremony__podium'));
        self::assertSame(['Duels', 'Équipes', 'Parieurs', 'Créateurs'], $wall->filter('.master-absolute__trophy')->each(static fn (Crawler $node): string => $node->text()));
        self::assertSame(['Alice', 'Bob', 'Chloé'], $wall->filter('.master-absolute__player-name')->each(static fn (Crawler $node): string => $node->text()));
        self::assertSame('Alice', $wall->filter('.master-absolute__player--winner .master-absolute__player-name')->text());

        $duels = $wall->filter('.master-absolute__row')->first();
        self::assertSame(['2e', '1re', '3e'], $duels->filter('.master-absolute__place')->each(static fn (Crawler $node): string => $node->text()));
        self::assertSame(['14 pts', '16 pts', '10 pts'], $duels->filter('.master-absolute__score')->each(static fn (Crawler $node): string => $node->text()));
        self::assertCount(1, $duels->filter('.master-absolute__cell--winner'));

        // Un joueur absent d'un classement prend la place attribuée, et sa
        // case le dit au lieu d'un score.
        self::assertSame(['absent', 'absent'], $wall->filter('.master-absolute__cell--absent .master-absolute__score')->each(static fn (Crawler $node): string => $node->text()));

        self::assertSame(['6', '8', '10'], $wall->filter('.master-absolute__total-value')->each(static fn (Crawler $node): string => $node->text()));
        self::assertStringContainsString('Le plus petit total gagne', $wall->filter('.master-absolute__total')->text());
        self::assertCount(0, $wall->filter('.master-absolute__tiebreak'));
    }

    #[TestDox('Deux joueurs au même total : le tableau dit que les duels départagent')]
    public function testTwoPlayersOnTheSameTotalTheTableSaysTheDuelsDecide(): void
    {
        $wall = $this->wall($this->absolute([
            $this->column(1, 'Alice', 'a', 6, [[1, '16 pts'], [2, '5 pts'], [2, '+20 jetons'], [1, '8 pts de vote']]),
            $this->column(2, 'Bob', 'b', 6, [[2, '14 pts'], [1, '9 pts'], [1, '+40 jetons'], [2, '3 pts de vote']]),
        ]));

        self::assertStringContainsString('classement des duels', $wall->filter('.master-absolute__tiebreak')->text());
    }

    #[TestDox('Une égalité que les duels ne tranchent pas : deux champions, et pas de ligne de départage')]
    public function testATieTheDuelsDoNotBreakCrownsBothAndClaimsNoTiebreak(): void
    {
        $wall = $this->wall($this->absolute([
            $this->column(1, 'Alice', 'a', 6, [[1, '16 pts'], [2, '5 pts'], [2, '+20 jetons'], [1, '8 pts de vote']]),
            $this->column(1, 'Bob', 'b', 6, [[1, '16 pts'], [1, '9 pts'], [1, '+40 jetons'], [3, '3 pts de vote']]),
            $this->column(3, 'Chloé', 'c', 9, [[3, '10 pts'], [3, '1 pt'], [1, '+40 jetons'], [2, '5 pts de vote']]),
        ]));

        self::assertSame(['Alice', 'Bob'], $wall->filter('.master-absolute__player--winner .master-absolute__player-name')->each(static fn (Crawler $node): string => $node->text()));
        self::assertCount(0, $wall->filter('.master-absolute__tiebreak'));
    }

    #[TestDox('Un champion absolu figé avant le tableau garde le podium')]
    public function testAnAbsoluteChampionFrozenBeforeTheTableKeepsThePodium(): void
    {
        $wall = $this->wall(new DecoratedTitle('t5', 'absolute_champion', 'Champion absolu', 5, true, [
            new TitleStanding(1, 'Alice', 'somme 6 · duels 2 · équipe 1 · paris 2 · créateurs 1', 'a', avatar: 'renard'),
        ]));

        self::assertCount(0, $wall->filter('.master-absolute'));
        self::assertCount(1, $wall->filter('.master-ceremony__standing'));
    }

    /**
     * @param list<TitleStanding> $standings
     */
    private function absolute(array $standings): DecoratedTitle
    {
        return new DecoratedTitle('t5', 'absolute_champion', 'Champion absolu', 5, true, $standings);
    }

    /**
     * @param list<array{int, string|null}> $cells la place et le score, dans l'ordre des trophées
     */
    private function column(int $rank, string $name, string $id, int $total, array $cells): TitleStanding
    {
        return new TitleStanding(
            $rank,
            $name,
            'somme '.$total,
            $id,
            avatar: 'renard',
            breakdown: \array_map(
                static fn (string $trophy, array $cell): array => ['trophy' => $trophy, 'rank' => $cell[0], 'score' => $cell[1], 'absent' => null === $cell[1]],
                ['duels', 'team', 'bettors', 'creators'],
                $cells,
            ),
            total: $total,
        );
    }

    private function wall(DecoratedTitle $current): Crawler
    {
        self::bootKernel();

        return new Crawler(self::getContainer()->get(Environment::class)->render('master/_ceremony.html.twig', [
            'titles' => [$current],
            'past' => [],
            'current' => $current,
            'next' => null,
        ]));
    }
}
