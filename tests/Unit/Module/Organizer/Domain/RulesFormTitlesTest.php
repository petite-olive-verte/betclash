<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Organizer\Domain;

use App\Module\Organizer\Domain\Exception\InvalidSetup;
use App\Module\Organizer\Domain\RulesForm;
use App\Tests\Support\UsesTheEditionRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Les titres de la cérémonie à l'étape 3 de l'assistant (#281) : les cases
 * cochées, dans l'ordre de leurs rangs.
 */
final class RulesFormTitlesTest extends TestCase
{
    use UsesTheEditionRules;

    private const array OPTIONS = [
        'best_slogan' => 'Meilleur slogan',
        'best_bettor' => 'Meilleur parieur',
        'team_champion' => 'Équipe championne',
    ];

    #[TestDox('Les titres cochés s\'enregistrent dans l\'ordre de leurs rangs ; un titre décoché sort, même avec un rang')]
    public function testCheckedTitlesAreKeptInRankOrder(): void
    {
        $rules = RulesForm::titles(self::theEditionRules(), ['titles' => [
            'team_champion' => ['on' => '1', 'order' => '3'],
            'best_slogan' => ['on' => '1', 'order' => '1'],
            'best_bettor' => ['order' => '2'],
        ]], self::OPTIONS);

        self::assertSame(['best_slogan', 'team_champion'], $rules->titles);
    }

    #[TestDox('Sans panneau des titres dans le formulaire, les titres ne changent pas')]
    public function testWithoutThePanelTheTitlesStay(): void
    {
        self::assertSame(self::theEditionRules()->titles, RulesForm::titles(self::theEditionRules(), [], self::OPTIONS)->titles);
    }

    #[TestDox('Le panneau montre les titres de la partie d\'abord, avec leur rang, puis les autres sans rang')]
    public function testThePanelListsTheEventTitlesFirst(): void
    {
        $rules = self::theEditionRules()->withTitles(['team_champion', 'best_slogan']);

        self::assertSame(
            [
                ['key' => 'team_champion', 'label' => 'Équipe championne', 'order' => 1],
                ['key' => 'best_slogan', 'label' => 'Meilleur slogan', 'order' => 2],
                ['key' => 'best_bettor', 'label' => 'Meilleur parieur', 'order' => null],
            ],
            RulesForm::titleChoices($rules, self::OPTIONS),
        );
    }

    #[TestDox('Après un refus, le panneau rend ce que l\'organisateur avait coché et tapé')]
    public function testAfterARefusalThePanelGivesBackTheInput(): void
    {
        $submitted = ['titles' => [
            'best_slogan' => ['on' => '1', 'order' => '2'],
            'best_bettor' => ['on' => '1', 'order' => '2'],
            'team_champion' => ['order' => '9'],
        ]];

        self::assertSame(
            [
                ['key' => 'best_slogan', 'label' => 'Meilleur slogan', 'order' => '2'],
                ['key' => 'best_bettor', 'label' => 'Meilleur parieur', 'order' => '2'],
                ['key' => 'team_champion', 'label' => 'Équipe championne', 'order' => null],
            ],
            RulesForm::titleChoices(self::theEditionRules(), self::OPTIONS, $submitted),
        );
    }

    /**
     * @param array<string, array<string, string>> $titles
     */
    #[DataProvider('refusedChoices')]
    #[TestDox('Un choix de titres se refuse : $_dataName')]
    public function testARefusedChoice(array $titles, string $message): void
    {
        $this->expectException(InvalidSetup::class);
        $this->expectExceptionMessage($message);

        RulesForm::titles(self::theEditionRules(), ['titles' => $titles], self::OPTIONS);
    }

    /**
     * @return iterable<string, array{array<string, array<string, string>>, string}>
     */
    public static function refusedChoices(): iterable
    {
        yield 'aucun titre coché' => [['best_slogan' => ['order' => '1']], 'Choisis au moins un titre à remettre.'];
        yield 'un rang vide' => [['best_slogan' => ['on' => '1', 'order' => '']], 'Donne un rang de révélation à « Meilleur slogan ».'];
        yield 'un rang qui n\'est pas un nombre' => [['best_slogan' => ['on' => '1', 'order' => 'premier']], 'Donne un rang de révélation à « Meilleur slogan ».'];
        yield 'deux fois le même rang' => [['best_slogan' => ['on' => '1', 'order' => '1'], 'best_bettor' => ['on' => '1', 'order' => '1']], 'Deux titres ont le rang 1'];
    }
}
