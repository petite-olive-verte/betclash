<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Config;

use App\Shared\DependencyInjection\Configuration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Yaml\Yaml;

/**
 * `config/betclash.yaml` remplace le système de modules : s'il est faux, toute
 * l'édition l'est. On le valide ici, hors conteneur.
 */
final class ConfigurationTest extends TestCase
{
    public function testLeFichierDeLEditionEstValideEtComplet(): void
    {
        $config = self::process(self::fichierDeLEdition());

        $event = self::section($config, 'event');
        self::assertSame("Olympiade de l'adresse", $event['name']);
        self::assertSame('Édition 2', $event['edition']);
        self::assertSame('olympiade-2026', $event['slug']);
        self::assertSame('Europe/Paris', $event['timezone']);
        self::assertSame('2026-10-10T10:00:00+02:00', $event['starts_at']);

        $duels = self::section($config, 'duels');
        self::assertSame(5, $duels['rounds']);
        self::assertSame(2, $duels['legs_to_win']);
        self::assertSame(['2-0' => 4, '2-1' => 3, '1-2' => 1, '0-2' => 0], $duels['points']);
        self::assertSame(-3, $duels['fixed_match_penalty']);

        $teams = self::section($config, 'teams');
        self::assertSame(4, $teams['count']);

        $betting = self::section($config, 'betting');
        self::assertSame(100, $betting['starting_tokens']);
        self::assertSame(0.20, $betting['max_stake_ratio']);
        self::assertSame(5, $betting['house_seed']);

        $rewards = self::section($betting, 'rewards');
        self::assertSame(10, $rewards['duel_won']);
        self::assertSame(10, $rewards['team_match_won']);
        self::assertSame(10, $rewards['game_approved']);
        self::assertSame(50, $rewards['best_game']);

        self::assertSame(
            ['duel_champion', 'team_champion', 'best_bettor', 'best_creator', 'absolute_champion'],
            $config['titles'],
        );
    }

    public function testLeStrictMinimumSuffitLeResteAUnDefaut(): void
    {
        $config = self::process([
            'event' => [
                'name' => 'Tournoi de garage',
                'edition' => 'Édition 1',
                'slug' => 'garage-2026',
                'starts_at' => '2026-06-01T14:00:00+02:00',
            ],
        ]);

        $event = self::section($config, 'event');
        self::assertSame('Europe/Paris', $event['timezone']);
        self::assertNull($event['ends_at']);

        self::assertSame(5, self::section($config, 'duels')['rounds']);
        self::assertSame(0.20, self::section($config, 'betting')['max_stake_ratio']);
        self::assertCount(5, self::section($config, 'titles'));
    }

    /**
     * @param array<mixed, mixed> $edition
     */
    #[DataProvider('editionsRefusees')]
    public function testUneEditionIncoherenteEstRefusee(array $edition): void
    {
        $this->expectException(InvalidConfigurationException::class);

        self::process($edition);
    }

    /**
     * @return iterable<string, array{array<mixed, mixed>}>
     */
    public static function editionsRefusees(): iterable
    {
        yield 'sans évènement' => [['duels' => ['rounds' => 3]]];
        yield 'slug majuscule' => [self::edition(['event' => ['slug' => 'Olympiade-2026']])];
        yield 'fuseau inconnu' => [self::edition(['event' => ['timezone' => 'Europe/Bretagne']])];
        yield 'date illisible' => [self::edition(['event' => ['starts_at' => 'samedi prochain']])];
        yield 'plafond au-delà de 100 %' => [self::edition(['betting' => ['max_stake_ratio' => 1.5]])];
        yield 'plafond nul' => [self::edition(['betting' => ['max_stake_ratio' => 0.0]])];
        yield 'barème vide' => [self::edition(['duels' => ['points' => []]])];
        yield 'pénalité positive' => [self::edition(['duels' => ['fixed_match_penalty' => 3]])];
        yield 'zéro tour' => [self::edition(['duels' => ['rounds' => 0]])];
    }

    /**
     * L'édition de référence, à laquelle on greffe l'incohérence à tester.
     *
     * @param array<string, array<string, mixed>> $ecarts
     *
     * @return array<mixed, mixed>
     */
    private static function edition(array $ecarts): array
    {
        $edition = self::fichierDeLEdition();

        foreach ($ecarts as $section => $valeurs) {
            $edition[$section] = \array_merge(self::section($edition, $section), $valeurs);
        }

        return $edition;
    }

    /**
     * @return array<mixed, mixed>
     */
    private static function fichierDeLEdition(): array
    {
        $fichier = Yaml::parseFile(\dirname(__DIR__, 4).'/config/betclash.yaml');
        self::assertIsArray($fichier);

        return self::section($fichier, 'betclash');
    }

    /**
     * @param array<mixed, mixed> $config
     *
     * @return array<mixed, mixed>
     */
    private static function section(array $config, string $cle): array
    {
        self::assertArrayHasKey($cle, $config);
        $section = $config[$cle];
        self::assertIsArray($section);

        return $section;
    }

    /**
     * @param array<mixed, mixed> $edition
     *
     * @return array<mixed, mixed>
     */
    private static function process(array $edition): array
    {
        return (new Processor())->processConfiguration(new Configuration(), [$edition]);
    }
}
