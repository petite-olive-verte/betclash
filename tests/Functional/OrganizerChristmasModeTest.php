<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Module\Core\Domain\EmailAddress;
use App\Module\Core\Domain\EventMode;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Entity\User;
use App\Module\Core\Repository\EventRepository;
use App\Module\Games\Contract\ScoringMode;
use App\Module\Games\Repository\GameRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Le mode de partie « Jeux de Noël Lyve » (#298) : choisi à la création, il
 * monte la soirée de Noël d'un coup, et l'assistant ne parle plus de duels.
 */
final class OrganizerChristmasModeTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();

        $entityManager = $this->entityManager();
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $camille = new User(EmailAddress::fromString('camille@exemple.fr'));
        $entityManager->persist($camille);
        $entityManager->flush();
        $this->client->loginUser($camille, 'organizer');
    }

    #[TestDox('Le formulaire de création propose les deux modes, l\'Olympiade cochée')]
    public function testTheCreationFormOffersBothModesOlympiadeChecked(): void
    {
        $crawler = $this->client->request('GET', '/evenements/nouveau');

        self::assertSame(
            ['Olympiade', 'Jeux de Noël Lyve'],
            $crawler->filter('.organizer-mode__title')->each(static fn ($title): string => \trim($title->text())),
        );
        self::assertSame('olympiade', $crawler->filter('input[name="mode"]:checked')->attr('value'));
    }

    #[TestDox('Sans choix, la partie est une Olympiade, comme avant')]
    public function testWithoutAChoiceTheGameIsAnOlympiade(): void
    {
        $this->client->request('GET', '/evenements/nouveau');
        $this->client->submitForm('Continuer', $this->details('Tournoi d\'hiver'));

        $event = $this->eventNamed('Tournoi d\'hiver');
        self::assertSame(EventMode::Olympiade, $event->getMode());
        self::assertSame([PhaseKind::Duels, PhaseKind::TeamMatches, PhaseKind::Vote, PhaseKind::Ceremony], $this->kinds($event));
        self::assertSame([], $this->games($event));
    }

    #[TestDox('En mode Noël, la partie naît avec son programme, ses trois jeux réglés et ses quatre titres')]
    public function testTheChristmasModeSetsTheWholeEveningUp(): void
    {
        $this->createsTheChristmasEvening();

        $event = $this->eventNamed('Noël Lyve-in');
        self::assertSame(EventMode::ChristmasLyve, $event->getMode());
        self::assertSame([PhaseKind::Slogans, PhaseKind::TeamMatches, PhaseKind::SloganVote, PhaseKind::Ceremony], $this->kinds($event));
        self::assertSame(
            ['18:00', '18:30', '22:00', '22:30'],
            \array_values(\array_map(static fn (Phase $phase): ?string => $phase->getStartsAt()?->setTimezone(new \DateTimeZone($event->getTimezone()))->format('H:i'), $event->getPhases()->toArray())),
        );
        self::assertSame(['best_slogan', 'best_bettor', 'team_champion', 'winner_of_winners'], $event->getRules()->titles);
        self::assertSame([
            'Bataille des ballons' => [ScoringMode::LastStanding, false],
            'Car-ton palet' => [ScoringMode::Points, true],
            'Pong-œuf' => [ScoringMode::Points, true],
        ], $this->games($event));
        self::assertResponseRedirects('/evenements/'.$event->getJoinCode()->value.'/assistant/format');
    }

    #[TestDox('Le mode se lit à l\'étape 1, et ne s\'y change plus')]
    public function testTheModeIsReadAtStepOneAndDoesNotChangeThere(): void
    {
        $event = $this->createsTheChristmasEvening();

        $crawler = $this->client->request('GET', $this->step($event, 'evenement'));
        self::assertSelectorTextContains('.organizer-mode-read', 'Jeux de Noël Lyve');
        self::assertCount(0, $crawler->filter('input[name="mode"]'));

        // Un envoi forgé ne le change pas.
        $this->client->submitForm('Continuer', ['name' => 'Noël Lyve-in']);
        $this->client->request('POST', $this->step($event, 'evenement'), ['mode' => 'olympiade'] + $crawler->filter('form.organizer-step-form')->form()->getValues());
        self::assertSame(EventMode::ChristmasLyve, $this->eventNamed('Noël Lyve-in')->getMode());
    }

    #[TestDox('L\'étape des jeux d\'une partie de Noël reprend les jeux de Noël, sans faire voter les joueurs')]
    public function testTheGamesStepOfAChristmasEveningTakesOverTheChristmasGames(): void
    {
        $event = $this->createsTheChristmasEvening();
        $crawler = $this->client->request('GET', $this->step($event, 'jeux'));

        self::assertCount(0, $crawler->filter('input[name="games_mode"]'));
        self::assertCount(0, $crawler->selectButton('Reprendre les jeux de l\'Olympiade'));

        $this->client->submitForm('Retirer « Pong-œuf »');
        $this->client->request('GET', $this->step($event, 'jeux'));
        $this->client->submitForm('Reprendre les jeux de Noël');

        self::assertSame([ScoringMode::Points, true], $this->games($this->eventNamed('Noël Lyve-in'))['Pong-œuf']);
        self::assertNotContains(PhaseKind::Vote, $this->kinds($this->eventNamed('Noël Lyve-in')));
    }

    #[TestDox('Un envoi forgé n\'ajoute ni duels ni vote du meilleur jeu à une partie de Noël, ni de jeu en duel ou en manches, et ne fait pas proposer les joueurs')]
    public function testForgedSubmissionsDoNotBringDuelsBack(): void
    {
        $event = $this->createsTheChristmasEvening();

        foreach (['duels', 'vote'] as $kind) {
            $crawler = $this->client->request('GET', $this->step($event, 'format'));
            $this->client->request('POST', $this->step($event, 'format'), ['action' => 'add', 'add' => $kind] + $crawler->filter('form.organizer-step-form')->form()->getPhpValues());
            self::assertResponseStatusCodeSame(422, $kind);
            self::assertSelectorTextContains('.organizer-error', 'ne se joue pas aux Jeux de Noël Lyve');
        }

        $crawler = $this->client->request('GET', $this->step($event, 'jeux'));
        $this->client->request('POST', $this->step($event, 'jeux'), ['games_mode' => 'players'] + $crawler->filter('form.organizer-step-form')->form()->getPhpValues());
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.organizer-error', 'les joueurs ne proposent pas de jeux');

        foreach (['duel' => 'legs', 'team' => 'legs'] as $format => $scoring) {
            $crawler = $this->client->request('GET', $this->step($event, 'jeux'));
            $this->client->request('POST', $this->step($event, 'jeux'), ['action' => 'game:add', 'game' => [
                'name' => 'Chamboule-tout', 'format' => $format, 'duration' => '10', 'scoring' => $scoring, 'betting' => 'yes',
                'material' => 'Des boîtes', 'rules' => 'On vise.', 'win' => 'Tout par terre',
            ]] + $crawler->filter('form.organizer-step-form')->form()->getPhpValues());
            self::assertResponseStatusCodeSame(422, $format);
            self::assertSelectorTextContains('.organizer-error', 'Aux Jeux de Noël Lyve, un jeu se joue en équipe');
        }

        $event = $this->eventNamed('Noël Lyve-in');
        self::assertSame([PhaseKind::Slogans, PhaseKind::TeamMatches, PhaseKind::SloganVote, PhaseKind::Ceremony], $this->kinds($event));
        self::assertSame(['Bataille des ballons', 'Car-ton palet', 'Pong-œuf'], \array_keys($this->games($event)));
    }

    #[TestDox('Aucune étape de l\'assistant d\'une partie de Noël ne parle de duels, de manches, de draft, de vote du meilleur jeu ni du temps des jeux')]
    public function testNoStepOfAChristmasEveningTalksAboutDuels(): void
    {
        $event = $this->createsTheChristmasEvening();
        $found = [];

        foreach (['evenement', 'format', 'points', 'jeux', 'organisation', 'recap'] as $step) {
            $crawler = $this->client->request('GET', $this->step($event, $step));
            self::assertResponseIsSuccessful($step);
            $text = \preg_replace('/\s+/u', ' ', $crawler->filter('body')->text()) ?? '';

            if (\preg_match_all('/[^.!?«»·]*\b(duels?|manches?|draft|capitaines?|1v1|samedi|dimanche|meilleur jeu|créateurs?|jokers?|grilles?|\d+ min|minutes)\b[^.!?«»·]*/iu', $text, $matches) > 0) {
                $found[$step] = \array_values(\array_unique(\array_map('trim', $matches[0])));
            }
        }

        self::assertSame([], $found, "Des phrases parlent encore de duels :\n".\print_r($found, true));
    }

    private function createsTheChristmasEvening(): Event
    {
        $this->client->request('GET', '/evenements/nouveau');
        $this->client->submitForm('Continuer', ['mode' => 'christmas_lyve'] + $this->details('Noël Lyve-in', '2026-12-17T18:00', '2026-12-17T23:00'));

        return $this->eventNamed('Noël Lyve-in');
    }

    /**
     * @return array<string, string>
     */
    private function details(string $name, string $startsAt = '2026-12-19T10:00', string $endsAt = '2026-12-20T19:00'): array
    {
        return ['name' => $name, 'subtitle' => '', 'starts_at' => $startsAt, 'ends_at' => $endsAt, 'venue' => ''];
    }

    /**
     * @return array<string, array{ScoringMode, bool}>
     */
    private function games(Event $event): array
    {
        $games = [];

        foreach (self::getContainer()->get(GameRepository::class)->catalogue($event) as $game) {
            $games[$game->getName()] = [$game->getScoring(), $game->opensBets()];
        }

        \ksort($games);

        return $games;
    }

    /**
     * @return list<PhaseKind>
     */
    private function kinds(Event $event): array
    {
        return \array_values(\array_map(static fn (Phase $phase): PhaseKind => $phase->getKind(), $event->getPhases()->toArray()));
    }

    private function eventNamed(string $name): Event
    {
        $this->entityManager()->clear();
        $event = self::getContainer()->get(EventRepository::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Event::class, $event);

        return $event;
    }

    private function step(Event $event, string $slug): string
    {
        return '/evenements/'.$event->getJoinCode()->value.'/assistant/'.$slug;
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
