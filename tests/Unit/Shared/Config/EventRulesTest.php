<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Config;

use App\Shared\Config\EventRules;
use App\Shared\Config\InvalidRules;
use App\Shared\Config\Scale;
use App\Shared\DependencyInjection\Configuration;
use App\Tests\Support\UsesTheEditionRules;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Yaml\Yaml;

/**
 * Les règles d'une partie vivent sur la partie (#171) : elles s'écrivent en
 * JSON dans `core_event.rules` et doivent se relire à l'identique, sans quoi
 * un barème changerait en silence entre deux requêtes.
 */
final class EventRulesTest extends TestCase
{
    use UsesTheEditionRules;

    #[TestDox('Les règles se relisent à l\'identique depuis ce qu\'elles écrivent')]
    public function testTheRulesReadBackIdenticallyFromWhatTheyWrite(): void
    {
        $rules = self::theEditionRules();

        $written = \json_decode((string) \json_encode($rules->toArray()), true);
        self::assertIsArray($written);
        $read = EventRules::fromArray($written);

        self::assertEquals($rules, $read);
        self::assertSame(4, $read->duels->pointsFor(3, 0));
        self::assertSame(1, $read->teams->pointsFor(2, 3));
        self::assertSame(0.2, $read->betting->maxStakeRatio);
        self::assertSame(0, $read->betting->rewards->bestGame);
    }

    #[TestDox('Les règles se construisent depuis betclash.yaml, et les doublures de test lui collent')]
    public function testTheRulesAreBuiltFromTheYamlAndTheTestDoublesMatchIt(): void
    {
        $yaml = Yaml::parseFile(\dirname(__DIR__, 4).'/config/betclash.yaml');
        self::assertIsArray($yaml);
        $config = (new Processor())->processConfiguration(new Configuration(), [$yaml['betclash'] ?? []]);

        self::assertEquals(self::theEditionRules(), EventRules::fromArray($config));
    }

    #[TestDox('Changer les manches gagnantes redonne un barème complet pour le nouveau format')]
    public function testChangingTheLegsToWinGivesACompleteScaleForTheNewFormat(): void
    {
        $rules = self::theEditionRules()->withDuelLegsToWin(2);

        self::assertSame(['2-0' => 4, '2-1' => 3, '1-2' => 1, '0-2' => 0], $rules->duels->points);
        self::assertSame($rules, $rules->withDuelLegsToWin(2));
    }

    #[TestDox("À trois manches, le barème par défaut est celui de l'édition")]
    public function testAtThreeLegsTheDefaultScaleIsTheEditionOne(): void
    {
        self::assertSame(self::theEditionRules()->duels->points, Scale::byDefault(3));
    }

    #[TestDox('Relu dans le désordre, un barème retrouve son ordre de lecture')]
    public function testReadInDisorderAScaleFindsItsReadingOrderAgain(): void
    {
        $data = self::theEditionRules()->toArray();
        $data['duels']['points'] = \array_reverse($data['duels']['points'], true);

        self::assertSame(['3-0', '3-1', '3-2', '2-3', '1-3', '0-3'], \array_keys(EventRules::fromArray($data)->duels->points));
    }

    #[TestDox('Un barème qui oublie un score possible se refuse')]
    public function testAScaleThatForgetsAPossibleScoreIsRefused(): void
    {
        $data = self::theEditionRules()->toArray();
        unset($data['duels']['points']['3-2']);

        $this->expectException(InvalidRules::class);
        $this->expectExceptionMessage('3-2');

        EventRules::fromArray($data);
    }

    #[TestDox('Un barème écrit pour un autre nombre de manches se refuse')]
    public function testAScaleWrittenForAnotherNumberOfLegsIsRefused(): void
    {
        $data = self::theEditionRules()->toArray();
        $data['teams']['legs_to_win'] = 2;

        $this->expectException(InvalidRules::class);

        EventRules::fromArray($data);
    }

    #[TestDox('Un plafond de mise hors de ]0 ; 1] se refuse')]
    public function testAStakeCapOutsideZeroOneIsRefused(): void
    {
        $data = self::theEditionRules()->toArray();
        $data['betting']['max_stake_ratio'] = 1.5;

        $this->expectException(InvalidRules::class);

        EventRules::fromArray($data);
    }
}
