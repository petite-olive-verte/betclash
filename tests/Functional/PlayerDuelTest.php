<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Service\GenerateRound;
use App\Module\Duels\Service\PublishRound;
use App\Module\Duels\Service\RecordLeg;
use App\Module\Duels\Service\UndoLastLeg;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Shared\Realtime\Topic;
use App\Tests\Support\SpyHub;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Uid\Uuid;

/**
 * « Ton duel » sur le téléphone (MVP-16, artboards « Joueur · Ton duel
 * annoncé », « ...en cours », « ...terminé »).
 *
 * La règle qui choisit le duel a ses tests sans base (`DuelFocusTest`) : ce
 * qu'on regarde ici, c'est l'écran — ce qu'il montre à chaque état, et ce
 * qu'il reçoit sans qu'on le recharge.
 */
final class PlayerDuelTest extends WebTestCase
{
    use StartsTheGame;

    private KernelBrowser $client;

    private string $code;

    private Uuid $eventId;

    /**
     * Les cookies de chaque téléphone : un seul navigateur les joue tour à
     * tour, et il faut pouvoir revenir à celui d'Alice après être passé par
     * celui de Bob.
     *
     * @var array<string, array<Cookie>>
     */
    private array $phones = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        SpyHub::forget();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        foreach (LedgerGuard::install() as $sql) {
            $entityManager->getConnection()->executeStatement($sql);
        }

        $event = self::getContainer()->get(OlympiadeFixtures::class)->load();
        $this->code = $event->getJoinCode()->value;
        $this->eventId = $event->getId();

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();
    }

    #[TestDox("Tant qu'aucun tour n'est publié, l'écran n'annonce aucun duel")]
    public function testUntilARoundIsPublishedTheScreenAnnouncesNoDuel(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');

        $this->opens('Alice');

        // La place est tenue quand même : c'est là que le tour publié
        // viendra s'afficher, sans que le téléphone recharge.
        self::assertSelectorExists('#ton-duel');
        self::assertSelectorNotExists('.focus__eyebrow');
    }

    #[TestDox("Le tour publié pose l'adversaire, le jeu et le rang de passage")]
    public function testThePublishedRoundLaysDownTheOpponentTheGameAndThePosition(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $duel = $this->publish()->getDuels()[0];
        $game = $this->gameOf($duel);

        $this->opens('Alice');

        self::assertSelectorTextContains('.focus__eyebrow', 'Ton duel');
        self::assertSelectorTextContains('.focus__eyebrow', 'Tour 1');
        self::assertSelectorTextContains('.focus__opponent', 'Bob');
        self::assertSelectorTextContains('.focus__game', $game);
        self::assertSelectorTextContains('.focus__table', 'Passage '.$duel->getPosition());
        // Le joueur sait ce qu'il joue avant de commencer, et l'écran lit le
        // format sur le duel plutôt que de le coder en dur (#134).
        self::assertSelectorTextContains('.focus__legs', 'Premier à 3 manches gagnantes');
    }

    #[TestDox('Chaque joueur voit son propre adversaire')]
    public function testEachPlayerSeesTheirOwnOpponent(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->publish();

        $this->opens('Bob');

        self::assertSelectorTextContains('.focus__opponent', 'Alice');
    }

    #[TestDox("Un spectateur n'a pas de duel à l'écran")]
    public function testASpectatorHasNoDuelOnScreen(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->joins('Zoé', 'spectator');
        $this->publish();

        $this->opens('Zoé');

        self::assertSelectorNotExists('.focus__eyebrow');
    }

    #[TestDox('La publication pousse la carte sur le canal privé de chaque joueur')]
    public function testPublishingPushesTheCardOnEachPlayerPrivateChannel(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');

        SpyHub::forget();
        $this->publish();

        $pushed = $this->pushedTo('Alice');

        self::assertCount(1, $pushed);
        self::assertTrue($pushed[0]->isPrivate());
        self::assertStringContainsString('<turbo-stream action="replace" target="ton-duel">', $pushed[0]->getData());
        self::assertStringContainsString('Bob', $pushed[0]->getData());

        // Bob reçoit la sienne, avec Alice en face.
        self::assertStringContainsString('Alice', $this->pushedTo('Bob')[0]->getData());
    }

    #[TestDox('Une manche saisie met le score à jour des deux côtés')]
    public function testARecordedLegUpdatesTheScoreOnBothSides(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $duel = $this->publish()->getDuels()[0];

        SpyHub::forget();
        $this->leg($duel, 'Alice');

        $this->opens('Alice');
        self::assertSelectorTextContains('.focus__score', '1 – 0');

        $this->opens('Bob');
        self::assertSelectorTextContains('.focus__score', '0 – 1');

        // Les deux téléphones l'apprennent sans recharger.
        self::assertCount(1, $this->pushedTo('Alice'));
        self::assertStringContainsString('0 – 1', $this->pushedTo('Bob')[0]->getData());
    }

    #[TestDox('La manche reprise par le greffier redescend le score')]
    public function testTheLegTakenBackByTheScorekeeperBringsTheScoreDown(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $duel = $this->publish()->getDuels()[0];
        $this->leg($duel, 'Alice');

        SpyHub::forget();
        self::getContainer()->get(UndoLastLeg::class)($duel);

        $this->opens('Alice');

        self::assertSelectorTextContains('.focus__score', '0 – 0');
        self::assertCount(1, $this->pushedTo('Alice'));
    }

    #[TestDox('Le verdict rend les points et les jetons sur deux lignes')]
    public function testTheVerdictGivesPointsAndTokensOnTwoLines(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $duel = $this->publish()->getDuels()[0];

        // L'édition se gagne en 3 manches (#134) : il en faut trois pour régler.
        $this->leg($duel, 'Alice');
        $this->leg($duel, 'Alice');
        $this->leg($duel, 'Alice');

        $this->opens('Alice');

        self::assertSelectorTextContains('.focus__outcome', 'Tu gagnes');
        self::assertSelectorTextContains('.focus__score', '3 – 0');
        // Barème de l'édition : 3–0 vaut 4 points, et le terrain verse 10 jetons.
        self::assertSelectorTextContains('.focus__points', '+4 pts');
        self::assertSelectorTextContains('.focus__tokens', '+10 jetons');
    }

    #[TestDox('Le vaincu lit sa défaite et ses points, sans prime')]
    public function testTheLoserReadsTheirDefeatAndTheirPointsWithoutABonus(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $duel = $this->publish()->getDuels()[0];

        $this->leg($duel, 'Alice');
        $this->leg($duel, 'Alice');
        $this->leg($duel, 'Alice');

        $this->opens('Bob');

        self::assertSelectorTextContains('.focus__outcome', 'Tu perds');
        self::assertSelectorTextContains('.focus__points', '0 pt');
        self::assertSelectorNotExists('.focus__tokens');
    }

    #[TestDox('Le duel joker se lit des deux côtés : un adversaire nommé, et la mention pour qui le tient')]
    public function testTheJokerDuelReadsFromBothSides(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->joins('Chloé');

        $round = $this->publish();
        $jokers = \array_values(\array_filter($round->getDuels(), static fn (Duel $duel): bool => $duel->isJoker()));

        self::assertCount(1, $jokers);

        $joker = $jokers[0];
        $holder = $joker->getJoker();
        self::assertInstanceOf(Participant::class, $holder);

        // Le joueur que l'effectif impair laissait seul : il a un adversaire
        // nommé, et son duel porte son jeu et son passage (#135).
        $this->opens($joker->getParticipantA()->getNickname());

        self::assertSelectorTextContains('.focus__opponent', $holder->getNickname());
        self::assertSelectorTextContains('.focus__opponent', '(joker)');
        self::assertSelectorTextContains('.focus__game', $this->gameOf($joker));
        self::assertSelectorTextContains('.focus__table', 'Passage 1');
    }

    /** Un tour composé et publié, comme le ferait le desk du commissaire. */
    private function publish(): Round
    {
        $event = $this->event();

        // La salle est au complet : le commissaire lance la partie, sans quoi
        // il n'y a ni tour ni marché (MVP-19b, #96).
        self::startTheGame($event);

        $preview = self::getContainer()->get(GenerateRound::class)($event);

        return self::getContainer()->get(PublishRound::class)($event, $preview);
    }

    /** Une manche pour ce joueur, comme le ferait le greffier. */
    private function leg(Duel $duel, string $nickname): void
    {
        self::getContainer()->get(RecordLeg::class)($duel, $this->participant($nickname));
    }

    /** Le nom du jeu que le catalogue donne à ce duel. */
    private function gameOf(Duel $duel): string
    {
        foreach (self::getContainer()->get(CatalogueReaderInterface::class)->forDuels($this->event()) as $game) {
            if ($duel->getGameId()?->equals($game->id) ?? false) {
                return $game->name;
            }
        }

        self::fail('Le duel ne porte aucun jeu du catalogue.');
    }

    /**
     * Ce qui est parti sur le canal privé de ce joueur.
     *
     * @return list<Update>
     */
    private function pushedTo(string $nickname): array
    {
        return SpyHub::on(Topic::participant($this->eventId, $this->participant($nickname)->getId()));
    }

    /** L'écran de la partie, tel que ce téléphone-là le voit. */
    private function opens(string $nickname): void
    {
        $jar = $this->client->getCookieJar();
        $jar->clear();

        foreach ($this->phones[$nickname] as $cookie) {
            $jar->set($cookie);
        }

        $this->client->request('GET', '/e/'.$this->code);

        self::assertResponseIsSuccessful();
    }

    /**
     * L'évènement, relu dans le gestionnaire d'entités du moment : chaque
     * requête du client redémarre le noyau, et détache ce qu'on tenait.
     */
    private function event(): Event
    {
        $event = self::getContainer()->get(EntityManagerInterface::class)->find(Event::class, $this->eventId);

        self::assertInstanceOf(Event::class, $event);

        return $event;
    }

    private function participant(string $nickname): Participant
    {
        $participant = self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Participant::class)
            ->findOneBy(['nickname' => $nickname]);

        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }

    private function joins(string $nickname, string $role = 'player'): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'nickname' => $nickname,
            'avatar' => 'renard',
            'role' => $role,
        ]);
        $this->client->followRedirect();

        self::assertResponseIsSuccessful();

        $this->phones[$nickname] = $this->client->getCookieJar()->all();
    }
}
