<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `betclash:simulate` pose la journée sur le papier avant le jour J
 * (doc/08-appariement-suisse.md §7). Elle ne touche pas la base : tout se joue
 * dans le domaine.
 *
 * Depuis MVP-13c (#123) il n'y a plus de paramètre à explorer ni de seed à
 * tirer : un jeu donne le round-robin de son effectif. Ce qui reste utile —
 * et ce qu'on vérifie ici — c'est de **voir** l'arithmétique de la journée,
 * les tours d'un jeu, et les jokers d'un effectif impair.
 */
final class SimulateCommandTest extends KernelTestCase
{
    #[TestDox('Un effectif pair donne N−1 tours, sans joker')]
    public function testAnEvenFieldGivesNMinusOneRoundsAndNoJoker(): void
    {
        $tester = $this->runCommand(['--players' => '10']);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();

        // Dix joueurs : neuf tours, 10 × 9 / 2 duels, et personne sans
        // adversaire.
        self::assertStringContainsString('Tours', $display);
        self::assertMatchesRegularExpression('/Tours\s+9/', $display);
        self::assertMatchesRegularExpression('/Duels\s+45/', $display);
        self::assertMatchesRegularExpression('/Jokers\s+0/', $display);
    }

    #[TestDox('Un effectif impair donne N tours, et un joker par tour')]
    public function testAnOddFieldGivesNRoundsAndOneJokerPerRound(): void
    {
        $tester = $this->runCommand(['--players' => '9']);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();

        // Neuf joueurs : la place vide du cercle ajoute un tour, et chaque
        // tour porte son joker — donc un par joueur.
        self::assertMatchesRegularExpression('/Tours\s+9/', $display);
        self::assertMatchesRegularExpression('/Duels\s+36/', $display);
        self::assertMatchesRegularExpression('/Jokers\s+9/', $display);
        self::assertStringContainsString('un par tour, donc un par joueur', $display);
    }

    #[TestDox('La commande imprime les tours du jeu, leurs passages et leurs jokers')]
    public function testTheCommandPrintsTheRoundsOfTheGameTheirPassagesAndTheirJokers(): void
    {
        // Sans option : c'est le round-robin qu'on vient lire, pas un total
        // qu'il faudrait déplier (récit 18).
        $tester = $this->runCommand(['--players' => '5']);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();

        self::assertStringContainsString('Tour 1', $display);
        self::assertStringContainsString('Tour 5', $display);
        self::assertStringContainsString('Passage', $display);
        self::assertStringContainsString('joker', $display);
    }

    #[TestDox('Le catalogue borne les jeux, et la commande en tire le total')]
    public function testTheCatalogueBoundsTheGamesAndTheCommandDerivesTheTotal(): void
    {
        $tester = $this->runCommand(['--players' => '4', '--games' => '8']);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();

        // Quatre joueurs, trois tours par jeu, huit jeux : vingt-quatre tours
        // et quarante-huit duels sur tout le catalogue (#123).
        self::assertStringContainsString('Le catalogue entier', $display);
        self::assertMatchesRegularExpression('/Tours\s+24/', $display);
        self::assertMatchesRegularExpression('/Duels\s+48/', $display);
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
