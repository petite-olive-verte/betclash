<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Config;

use App\Shared\DependencyInjection\Configuration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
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
    #[TestDox("Le fichier de l'édition est valide et complet")]
    public function testTheEditionFileIsValidAndComplete(): void
    {
        $config = self::process(self::editionFile());

        $event = self::section($config, 'event');
        self::assertSame("Olympiade de l'adresse", $event['name']);
        self::assertSame('Édition 2', $event['edition']);
        self::assertSame('olympiade-2026', $event['slug']);
        self::assertSame('Europe/Paris', $event['timezone']);
        self::assertSame('2026-10-10T10:00:00+02:00', $event['starts_at']);

        $duels = self::section($config, 'duels');
        self::assertSame(3, $duels['legs_to_win']);
        self::assertSame(
            ['3-0' => 4, '3-1' => 3, '3-2' => 3, '2-3' => 1, '1-3' => 1, '0-3' => 0],
            $duels['points'],
        );
        self::assertSame(-3, $duels['fixed_match_penalty']);

        // Le dimanche se joue au format du samedi : 3 manches gagnantes, et
        // le barème des duels ligne pour ligne (#148). Ce qui se règle ici
        // est la **taille** d'une équipe, dont le nombre d'équipes se déduit
        // de l'effectif (#137).
        $teams = self::section($config, 'teams');
        self::assertSame(4, $teams['size']);
        self::assertSame(3, $teams['legs_to_win']);
        self::assertSame(
            ['3-0' => 4, '3-1' => 3, '3-2' => 3, '2-3' => 1, '1-3' => 1, '0-3' => 0],
            $teams['points'],
        );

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

        // Les deux bornes du jour et de la nuit (#139), lues dans le fuseau
        // déjà déclaré pour la partie.
        $display = self::section($config, 'display');
        self::assertSame('08:00', $display['light_from']);
        self::assertSame('19:00', $display['light_until']);
    }

    #[TestDox('Le strict minimum suffit, le reste a un défaut')]
    public function testTheBareMinimumIsEnoughTheRestHasADefault(): void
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

        // Les défauts se tiennent entre eux : un barème par défaut écrit pour un
        // autre format que le `legs_to_win` par défaut ferait refuser une
        // édition minimale, qui ne demande pourtant rien.
        $duels = self::section($config, 'duels');
        self::assertSame(3, $duels['legs_to_win']);
        self::assertSame(
            ['3-0' => 4, '3-1' => 3, '3-2' => 3, '2-3' => 1, '1-3' => 1, '0-3' => 0],
            $duels['points'],
        );

        $teams = self::section($config, 'teams');
        self::assertSame(3, $teams['legs_to_win']);
        self::assertSame(
            ['3-0' => 4, '3-1' => 3, '3-2' => 3, '2-3' => 1, '1-3' => 1, '0-3' => 0],
            $teams['points'],
        );

        self::assertSame(0.20, self::section($config, 'betting')['max_stake_ratio']);
        self::assertCount(5, self::section($config, 'titles'));

        $display = self::section($config, 'display');
        self::assertSame('08:00', $display['light_from']);
        self::assertSame('19:00', $display['light_until']);
    }

    /**
     * @param array<mixed, mixed> $edition
     */
    #[DataProvider('rejectedEditions')]
    #[TestDox('Une édition incohérente est refusée')]
    public function testAnInconsistentEditionIsRejected(array $edition): void
    {
        $this->expectException(InvalidConfigurationException::class);

        self::process($edition);
    }

    /**
     * @return iterable<string, array{array<mixed, mixed>}>
     */
    public static function rejectedEditions(): iterable
    {
        yield 'sans évènement' => [['duels' => ['legs_to_win' => 3]]];
        yield 'slug majuscule' => [self::edition(['event' => ['slug' => 'Olympiade-2026']])];
        yield 'fuseau inconnu' => [self::edition(['event' => ['timezone' => 'Europe/Bretagne']])];
        yield 'date illisible' => [self::edition(['event' => ['starts_at' => 'samedi prochain']])];
        yield 'plafond au-delà de 100 %' => [self::edition(['betting' => ['max_stake_ratio' => 1.5]])];
        yield 'plafond nul' => [self::edition(['betting' => ['max_stake_ratio' => 0.0]])];
        yield 'barème vide' => [self::edition(['duels' => ['points' => []]])];
        yield 'pénalité positive' => [self::edition(['duels' => ['fixed_match_penalty' => 3]])];
        yield 'zéro manche gagnante' => [self::edition(['duels' => ['legs_to_win' => 0]])];

        // Un barème qui ne couvre pas son format rendrait 0 point en silence,
        // sur tous les duels de la journée. Il se refuse à la compilation.
        yield 'barème sans le côté du perdant' => [self::edition(['duels' => [
            'legs_to_win' => 3,
            'points' => ['3-0' => 4, '3-1' => 3, '3-2' => 3],
        ]])];
        yield 'barème écrit pour un autre format' => [self::edition(['duels' => [
            'legs_to_win' => 3,
            'points' => ['2-0' => 4, '2-1' => 3, '1-2' => 1, '0-2' => 0],
        ]])];
        yield 'barème avec un score impossible' => [self::edition(['duels' => [
            'legs_to_win' => 2,
            'points' => ['2-0' => 4, '2-1' => 3, '1-2' => 1, '0-2' => 0, '3-0' => 5],
        ]])];

        // Deux bornes égales, inversées ou mal écrites laisseraient la salle
        // dans un mode qu'on ne comprendrait qu'en cours de partie. Elles se
        // refusent à la compilation, comme un barème qui ne couvre pas son
        // format (#134).
        yield 'borne du matin illisible' => [self::edition(['display' => ['light_from' => 'le matin']])];
        yield 'borne du soir sans les minutes' => [self::edition(['display' => ['light_until' => '19']])];
        yield 'heure impossible' => [self::edition(['display' => ['light_from' => '25:00']])];
        yield 'minutes impossibles' => [self::edition(['display' => ['light_until' => '19:60']])];
        yield 'bornes égales' => [self::edition(['display' => ['light_from' => '08:00', 'light_until' => '08:00']])];
        yield 'bornes inversées' => [self::edition(['display' => ['light_from' => '19:00', 'light_until' => '08:00']])];

        // Le dimanche a son propre format, donc sa propre cohérence à tenir.
        yield "barème d'équipe écrit pour un autre format" => [self::edition(['teams' => [
            'legs_to_win' => 3,
            'points' => ['2-0' => 4, '2-1' => 3, '1-2' => 1, '0-2' => 0],
        ]])];
        // Les deux journées partagent un format, pas une section : le
        // dimanche se valide toujours contre la sienne.
        yield "format d'équipe changé sans son barème" => [self::edition(['teams' => [
            'legs_to_win' => 2,
        ]])];
    }

    /**
     * L'édition de référence, à laquelle on greffe l'incohérence à tester.
     *
     * @param array<string, array<string, mixed>> $gaps
     *
     * @return array<mixed, mixed>
     */
    private static function edition(array $gaps): array
    {
        $edition = self::editionFile();

        foreach ($gaps as $section => $values) {
            $edition[$section] = \array_merge(self::section($edition, $section), $values);
        }

        return $edition;
    }

    /**
     * @return array<mixed, mixed>
     */
    private static function editionFile(): array
    {
        $file = Yaml::parseFile(\dirname(__DIR__, 4).'/config/betclash.yaml');
        self::assertIsArray($file);

        return self::section($file, 'betclash');
    }

    /**
     * @param array<mixed, mixed> $config
     *
     * @return array<mixed, mixed>
     */
    private static function section(array $config, string $key): array
    {
        self::assertArrayHasKey($key, $config);
        $section = $config[$key];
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
