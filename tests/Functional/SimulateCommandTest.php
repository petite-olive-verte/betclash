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
        $tester = $this->runCommand(['--players' => '24', '--rounds' => '8', '--runs' => '50']);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('50 sur 50', $tester->getDisplay());
        self::assertStringContainsString('sans relâcher la moindre contrainte', $tester->getDisplay());
    }

    #[TestDox('Une seule édition se détaille tour par tour')]
    public function testASingleEditionIsDetailedRoundByRound(): void
    {
        $tester = $this->runCommand(['--players' => '8', '--rounds' => '3']);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();

        self::assertStringContainsString('Tour 1', $display);
        self::assertStringContainsString('Tour 3', $display);
        self::assertStringContainsString('Classement final', $display);
        self::assertStringContainsString('Écart de rang', $display);
        self::assertStringContainsString('Passage', $display);
    }

    #[TestDox('Plus de tours que d\'adversaires : la commande le dit')]
    public function testMoreRoundsThanOpponentsIsReported(): void
    {
        // Huit joueurs, huit tours : sept adversaires possibles chacun, donc
        // le dernier tour rejoue forcément une paire.
        $tester = $this->runCommand(['--players' => '8', '--rounds' => '8', '--runs' => '5']);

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
