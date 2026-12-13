<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\ChristmasFixtures;
use App\Module\Core\Entity\Event;
use App\Module\Core\Service\ChangePhase;
use App\Module\Core\Service\DeskGuide;
use App\Module\Teams\Repository\TeamRepository;
use App\Module\Teams\Service\WriteSlogan;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Le tuto des Jeux de Noël Lyve (#298) : le guide de Direction suit la
 * soirée de bout en bout, et n'y parle jamais de duels, de manches, de
 * draft ni de vote du meilleur jeu.
 */
final class ChristmasDeskGuideTest extends KernelTestCase
{
    /** Ce qu'une soirée sans duels ne doit pas lire dans son guide. */
    private const string OFF_TOPIC = '/duel|manche|draft|capitaine|1v1|samedi|dimanche|meilleur jeu|vote du meilleur/iu';

    protected function setUp(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    #[TestDox('Le guide d\'une soirée de Noël suit ses cinq moments, sans un mot de duel')]
    public function testTheGuideFollowsTheWholeEveningWithoutAWordOfDuels(): void
    {
        $event = self::getContainer()->get(ChristmasFixtures::class)->load('noel-lyve', 'Noël Lyve-in', 2)['event'];
        $phases = self::getContainer()->get(ChangePhase::class);
        $guides = [];

        $guides[] = $this->guide($event);
        $phases->start($event);
        $guides[] = $this->guide($event);

        foreach (\array_slice(self::getContainer()->get(TeamRepository::class)->ofEvent($event), 0, 2) as $team) {
            self::getContainer()->get(WriteSlogan::class)->byDesk($team, 'Joyeux '.$team->getName());
        }

        foreach ([1, 2, 3] as $_) {
            $phases->next($event);
            $guides[] = $this->guide($event);
        }

        self::assertSame(['Avant le lancement', 'Slogans', 'Matchs d\'équipe', 'Vote du slogan', 'Cérémonie'], \array_column($guides, 'title'));

        foreach ($guides as ['title' => $title, 'lines' => $lines]) {
            foreach ($lines as $line) {
                self::assertDoesNotMatchRegularExpression(self::OFF_TOPIC, $line, \sprintf('Dans le guide « %s ».', $title));
            }
        }

        // Le moment des paris est au programme des matchs (#294).
        self::assertContains('Ouvrir les paris au mur', \array_map(static fn (string $line): string => \explode(' — ', $line)[0], $guides[2]['lines']));
    }

    /**
     * Le titre du guide, et chaque étape en une ligne : « libellé — indice ».
     *
     * @return array{title: string, lines: list<string>}
     */
    private function guide(Event $event): array
    {
        $guide = self::getContainer()->get(DeskGuide::class)->of($event);
        $lines = [];

        foreach ($guide->steps as $step) {
            $lines[] = $step->label.' — '.$step->hint;
        }

        return ['title' => $guide->title, 'lines' => $lines];
    }
}
