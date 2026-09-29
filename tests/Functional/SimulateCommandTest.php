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
 * Depuis MVP-13d (#133), la journée est **un tour par jeu**, et la rotation des
 * adversaires avance d'un jeu au suivant. Ce qu'on vient lire, c'est donc le
 * samedi entier : qui affronte qui à chaque jeu, qui tient le joker, et ce que
 * le catalogue répète quand il dépasse le cercle.
 */
final class SimulateCommandTest extends KernelTestCase
{
    #[TestDox('La journée compte un tour par jeu')]
    public function testTheDayHasOneRoundPerGame(): void
    {
        $tester = $this->runCommand(['--players' => '10', '--games' => '8']);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();

        // Dix joueurs, huit jeux : huit tours de cinq duels, et personne sans
        // adversaire — donc aucun duel joker.
        self::assertMatchesRegularExpression('/Tours\s+8/', $display);
        self::assertMatchesRegularExpression('/Duels\s+40/', $display);
        self::assertMatchesRegularExpression('/Duels joker\s+0/', $display);
    }

    #[TestDox('Un effectif impair donne un joker par tour')]
    public function testAnOddFieldGivesOneJokerPerRound(): void
    {
        $tester = $this->runCommand(['--players' => '9', '--games' => '8']);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();

        // Neuf joueurs, huit jeux : la place vide est pourvue, donc huit tours
        // de **cinq** duels — quatre paires du cercle et un duel joker (#135).
        // Le cercle compte neuf tours, donc un joueur ne tient jamais le joker.
        self::assertMatchesRegularExpression('/Tours\s+8/', $display);
        self::assertMatchesRegularExpression('/Duels\s+40/', $display);
        self::assertMatchesRegularExpression('/Duels joker\s+8/', $display);
    }

    #[TestDox('La commande imprime chaque tour, son jeu, ses passages et son joker')]
    public function testTheCommandPrintsEachRoundItsGameItsPassagesAndItsJoker(): void
    {
        $tester = $this->runCommand(['--players' => '5', '--games' => '3']);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();

        self::assertStringContainsString('Tour 1', $display);
        self::assertStringContainsString('Tour 3', $display);
        self::assertStringNotContainsString('Tour 4', $display);
        self::assertStringContainsString('Passage', $display);
        self::assertStringContainsString('joker', $display);
    }

    #[TestDox('Un catalogue plus long que le cercle annonce ce qu\'il répète')]
    public function testACatalogueLongerThanTheCircleAnnouncesWhatItRepeats(): void
    {
        $tester = $this->runCommand(['--players' => '4', '--games' => '8']);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();

        // Quatre joueurs : le cercle compte trois tours pour huit jeux, donc la
        // rotation boucle et les cinq derniers tours rejouent des paires déjà
        // vues (#133).
        self::assertMatchesRegularExpression('/Tours\s+8/', $display);
        self::assertMatchesRegularExpression('/Duels\s+16/', $display);
        self::assertMatchesRegularExpression('/Revanches\s+10 — le cercle compte 3 tours/', $display);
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
