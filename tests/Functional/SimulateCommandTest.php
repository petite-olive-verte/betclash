<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `betclash:simulate` sert à choisir les paramètres d'une édition avant le
 * jour J (doc/08-appariement-suisse.md §7). Elle ne touche pas la base : tout
 * se joue dans le domaine.
 */
final class SimulateCommandTest extends KernelTestCase
{
    #[TestDox("L'édition de référence tient sur cinquante seeds")]
    public function testTheReferenceEditionHoldsOverFiftySeeds(): void
    {
        $tester = $this->runCommand(['--players' => '24', '--rounds' => '5', '--games' => '8', '--tables' => '2', '--runs' => '50']);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('50 sur 50', $tester->getDisplay());
        self::assertStringContainsString('sans relâcher la moindre contrainte', $tester->getDisplay());
    }

    #[TestDox('Une seule édition se détaille tour par tour')]
    public function testASingleEditionIsDetailedRoundByRound(): void
    {
        $tester = $this->runCommand(['--players' => '8', '--rounds' => '3', '--games' => '4']);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();

        self::assertStringContainsString('Tour 1', $display);
        self::assertStringContainsString('Tour 3', $display);
        self::assertStringContainsString('Classement final', $display);
        self::assertStringContainsString('Écart de rang', $display);
    }

    #[TestDox('Un catalogue trop court est signalé, pas subi')]
    public function testATooShortCatalogueIsReportedRatherThanEndured(): void
    {
        $tester = $this->runCommand(['--players' => '24', '--games' => '2', '--tables' => '2', '--runs' => '2']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Le catalogue offre 4 terrain(s)', $tester->getDisplay());
        self::assertStringContainsString('ajoute des jeux ou des terrains', $tester->getDisplay());
    }

    #[TestDox('Un catalogue serré relâche, et le dit')]
    public function testATightCatalogueRelaxesAndSaysSo(): void
    {
        $tester = $this->runCommand(['--players' => '8', '--rounds' => '5', '--games' => '4', '--runs' => '5']);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('relâcher une contrainte', $tester->getDisplay());
    }

    #[TestDox('Un paramètre absurde est refusé avant de simuler')]
    public function testAnAbsurdParameterIsRefusedBeforeSimulating(): void
    {
        $tester = $this->runCommand(['--players' => '1']);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString('au moins deux joueurs', $tester->getDisplay());
    }

    /** @param array<string, string> $options */
    private function runCommand(array $options): CommandTester
    {
        $tester = new CommandTester((new Application(self::bootKernel()))->find('betclash:simulate'));
        $tester->execute($options);

        return $tester;
    }
}
