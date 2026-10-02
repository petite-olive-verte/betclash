<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Entity\Participant;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Service\CancelDuel;
use App\Module\Duels\Service\GenerateRound;
use App\Module\Duels\Service\PublishRound;
use App\Module\Duels\Service\RecordLeg;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Tests\Support\Avatars;
use App\Tests\Support\SpyHub;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;

/**
 * La grille du tour côté joueur (MVP-17).
 *
 * Elle n'a pas d'artboard : les vingt écrans de `design/Écran Joueur.dc.html`
 * n'en contiennent aucun, et la seule grille du dépôt est celle de l'écran
 * maître, en 1920×1080. Ce qu'on vérifie ici est donc le contenu, pas la
 * forme : tous les duels, leur état, leur score, et le chemin vers le marché
 * quand il y en a un.
 */
final class PlayerRoundTest extends WebTestCase
{
    use StartsTheGame;

    private KernelBrowser $client;

    private string $code;

    /** @var array<string, array<Cookie>> */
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

        $this->code = self::getContainer()->get(OlympiadeFixtures::class)->load()->getJoinCode()->value;

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();
    }

    #[TestDox("Sans session, la grille renvoie vers l'entrée par code")]
    public function testWithoutASessionTheGridSendsBackToTheCodeEntry(): void
    {
        $this->client->request('GET', $this->url());

        self::assertResponseRedirects('/j/'.$this->code);
    }

    #[TestDox('Un code de partie inconnu rend la page « code inconnu »')]
    public function testAnUnknownJoinCodeRendersTheUnknownCodePage(): void
    {
        $this->client->request('GET', '/e/ZZZZZZ/round');

        self::assertResponseStatusCodeSame(404);
    }

    #[TestDox('La grille porte tous les duels du tour publié, jokers compris')]
    public function testTheGridCarriesEveryDuelOfThePublishedRound(): void
    {
        $this->threePlayers();
        $this->publishARound();

        $this->opens('Alice');

        self::assertSelectorTextContains('#round-1', 'Alice');
        self::assertSelectorTextContains('#round-1', 'Bob');
        self::assertSelectorTextContains('#round-1', 'Chloé');
    }

    #[TestDox('Le jeu est nommé une fois, en tête du tour, et la carte porte le passage')]
    public function testTheGameIsNamedOnceAtTheHeadOfTheRoundAndTheCardCarriesThePosition(): void
    {
        $this->threePlayers();
        $round = $this->publishARound();
        $game = $this->gameNameOf($round);

        $crawler = $this->opens('Alice');

        // Le jeu du tour, une fois : le tour suivant en prendra un autre (#99).
        self::assertSelectorTextContains('#round-1 .grid-round__title', 'Tour 1 · '.$game);
        $card = $crawler->filter('#round-1 .grid-duel')->first();

        // La carte dit où le duel passe dans la file, et ne répète pas le jeu.
        // Trois joueurs : le joker ouvre la file au passage 1, et la grille le
        // range à sa place plutôt qu'en fin de liste (#123).
        self::assertStringContainsString('Passage 1', $card->text());
        self::assertStringNotContainsString($game, $card->text());
        self::assertSame([1, 2], \array_map(
            static fn (Duel $duel): ?int => $duel->getPosition(),
            $round->getDuels(),
        ));
    }

    #[TestDox("Chaque ligne porte l'état de son duel")]
    public function testEachRowCarriesTheStateOfItsDuel(): void
    {
        $this->threePlayers();
        $this->publishARound();

        $this->opens('Alice');

        self::assertSelectorTextContains('#round-1', 'À venir');
        // Le duel joker a sa ligne comme les autres, avec ses deux camps : ce
        // qui le distingue est la mention à côté du pseudo qui le tient (#135).
        self::assertSelectorTextContains('#round-1', '(joker)');
    }

    #[TestDox('Une ligne mène au marché de son duel')]
    public function testARowLeadsToTheMarketOfItsDuel(): void
    {
        $this->threePlayers();
        $this->publishARound();

        $this->opens('Alice');

        self::assertSelectorExists('a.grid-duel[href*="/market/"]');
    }

    #[TestDox('Un duel joker a son marché, donc sa ligne mène quelque part')]
    public function testAJokerDuelHasItsMarketAndThereforeItsLink(): void
    {
        $this->threePlayers();
        $this->publishARound();

        $this->opens('Alice');

        // Trois joueurs : un duel et un duel joker, tous deux avec leur marché
        // depuis #135. Les deux lignes mènent donc au leur — le tour n'a plus
        // de trou dans le programme des paris.
        self::assertSelectorCount(2, '.grid-duel');
        self::assertSelectorCount(2, 'a.grid-duel');
    }

    #[TestDox('Le score du duel en cours est lisible depuis la grille')]
    public function testTheScoreOfTheRunningDuelIsReadableFromTheGrid(): void
    {
        $this->threePlayers();
        $round = $this->publishARound();
        $duel = $this->playedDuelOf($round);

        self::getContainer()->get(RecordLeg::class)($duel, $duel->getParticipantA(), null);

        $this->opens('Alice');

        self::assertSelectorTextContains('#round-1', 'En cours');
        self::assertSelectorTextContains('#round-1 .grid-duel__score', '1');
    }

    #[TestDox('Deux tours qui se chevauchent restent séparés, le plus récent en tête')]
    public function testTwoOverlappingRoundsStaySeparateWithTheMostRecentFirst(): void
    {
        $this->threePlayers();
        $this->publishARound();
        $this->publishARound();

        $crawler = $this->opens('Alice');

        // Le tour du haut est le plus récent : c'est celui sur lequel on parie.
        // Chacun annonce son jeu, une fois, en tête de son bloc (#99).
        $titles = $crawler->filter('.grid-round__title')->each(static fn ($title): string => \trim($title->text()));

        self::assertCount(2, $titles);
        self::assertStringStartsWith('Tour 2 · ', $titles[0]);
        self::assertStringStartsWith('Tour 1 · ', $titles[1]);
        self::assertNotSame($titles[0], $titles[1]);
    }

    #[TestDox("Le joueur engagé dans un duel annoncé n'est pas invité à parier dessus")]
    public function testAPlayerEngagedInAnAnnouncedDuelIsNotInvitedToBetOnIt(): void
    {
        $this->fourPlayers();
        $this->publishARound();

        $crawler = $this->opens('Alice');

        // Effectif pair : deux duels, chacun son marché, aucun joker. Alice
        // joue dans un seul des deux — sa carte est celle qui porte son pseudo.
        self::assertSelectorCount(2, 'a.grid-duel');

        $mine = $this->cardsOf($crawler, 'Alice');

        self::assertCount(1, $mine);

        // Le libellé change, il ne disparaît pas : sur un téléphone la carte
        // entière est l'action, et un lien sans intitulé ne se lit pas.
        self::assertStringNotContainsString('Parier sur ce duel', $mine->text());
        self::assertStringContainsString('Voir le marché', $mine->text());
    }

    #[TestDox('La carte de son duel reste un lien vers le marché, pour suivre les cotes')]
    public function testTheCardOfTheirOwnDuelStaysALinkToTheMarketToFollowTheOdds(): void
    {
        $this->fourPlayers();
        $this->publishARound();

        $crawler = $this->opens('Alice');
        $mine = $this->cardsOf($crawler, 'Alice');

        self::assertCount(1, $mine);

        // Ne pas proposer de miser n'est pas retirer le marché : c'est là qu'il
        // lit ce que la salle a misé sur lui, et à quelle cote.
        self::assertSame('a', $mine->nodeName());
        self::assertStringContainsString('/market/', (string) $mine->attr('href'));
    }

    #[TestDox("Le duel où le lecteur ne joue pas l'invite toujours à parier")]
    public function testTheDuelTheReaderIsNotPlayingInStillInvitesThemToBet(): void
    {
        $this->fourPlayers();
        $this->publishARound();

        $crawler = $this->opens('Alice');

        // La correction ne coûte pas au joueur les paris qu'il peut réellement
        // poser : l'autre duel du tour reste une invitation à miser.
        $theirs = $this->cardsOtherThan($crawler, 'Alice');

        self::assertCount(1, $theirs);
        self::assertStringContainsString('Parier sur ce duel', $theirs->text());
    }

    #[TestDox('Son duel en cours se lit comme avant, sans invitation à parier')]
    public function testTheirRunningDuelReadsAsBeforeWithoutAnyInvitationToBet(): void
    {
        $this->fourPlayers();
        $round = $this->publishARound();
        $duel = $this->duelOf($round, 'Alice');

        self::getContainer()->get(RecordLeg::class)($duel, $this->participant('Alice'), null);

        // Le libellé de sa carte ne dépend pas de l'état de son duel : un état
        // futur ne doit pas pouvoir rouvrir le défaut.
        $this->assertReadsTheMarketWithoutBetting($this->cardsOf($this->opens('Alice'), 'Alice'), 'En cours');
    }

    #[TestDox('Son duel terminé se lit comme avant, sans invitation à parier')]
    public function testTheirSettledDuelReadsAsBeforeWithoutAnyInvitationToBet(): void
    {
        $this->fourPlayers();
        $round = $this->publishARound();
        $duel = $this->duelOf($round, 'Alice');
        $recordLeg = self::getContainer()->get(RecordLeg::class);

        for ($leg = 0; $leg < $duel->getLegsToWin(); ++$leg) {
            // Alice gagne, quel que soit le camp que l'appariement lui a donné.
            $recordLeg($duel, $this->participant('Alice'), null);
        }

        $this->assertReadsTheMarketWithoutBetting($this->cardsOf($this->opens('Alice'), 'Alice'), 'Terminé');
    }

    #[TestDox('Son duel annulé puis rejoué ne lui propose de miser sur aucune des deux cartes')]
    public function testTheirCancelledThenReplayedDuelInvitesThemToBetOnNeitherCard(): void
    {
        $this->fourPlayers();
        $round = $this->publishARound();

        self::getContainer()->get(CancelDuel::class)($this->duelOf($round, 'Alice'), 'Terrain inondé', replay: true);

        $this->publishARound();

        $cards = $this->cardsOf($this->opens('Alice'), 'Alice');

        // Deux cartes : le duel remboursé, qu'il peut relire, et celui qu'on
        // rejoue. Ni l'une ni l'autre ne l'invite à miser sur lui-même.
        self::assertCount(2, $cards);
        // La grille pose le tour le plus récent en tête : le duel qu'on rejoue,
        // puis celui qu'on a annulé.
        self::assertSame(['À venir', 'Annulé'], $this->statusesOf($cards));

        foreach ($this->textsOf($cards) as $text) {
            self::assertStringNotContainsString('Parier sur ce duel', $text);
            self::assertStringContainsString('Voir le marché', $text);
        }
    }

    #[TestDox('Le spectateur, qui ne joue dans aucun duel, se voit proposer les deux')]
    public function testASpectatorWhoPlaysInNoDuelIsOfferedBothOfThem(): void
    {
        $this->fourPlayers();
        $this->joins('Ernest', 'spectator');
        $this->publishARound();

        $crawler = $this->opens('Ernest');
        $cards = $crawler->filter('a.grid-duel');

        // Il n'est d'aucun camp : la grille ne lui retire rien.
        self::assertCount(2, $cards);

        foreach ($this->textsOf($cards) as $text) {
            self::assertStringContainsString('Parier sur ce duel', $text);
        }
    }

    /**
     * La carte du duel du lecteur, dans cet état, mène au marché sans l'inviter
     * à miser dessus.
     */
    private function assertReadsTheMarketWithoutBetting(Crawler $cards, string $status): void
    {
        self::assertCount(1, $cards);
        self::assertSame([$status], $this->statusesOf($cards));
        self::assertStringNotContainsString('Parier sur ce duel', $cards->text());
        self::assertStringContainsString('Voir le marché', $cards->text());
    }

    /**
     * L'état que chaque carte affiche, dans l'ordre où la grille les pose.
     *
     * @return list<string>
     */
    private function statusesOf(Crawler $cards): array
    {
        return $cards->each(static fn (Crawler $card): string => $card->filter('.badge')->text());
    }

    /**
     * Le texte de chaque carte, une entrée par carte : `Crawler::text()` ne lit
     * que la première, et une assertion qui s'y fie n'en vérifie qu'une.
     *
     * @return list<string>
     */
    private function textsOf(Crawler $cards): array
    {
        return $cards->each(static fn (Crawler $card): string => $card->text());
    }

    /**
     * Les cartes des duels où joue ce pseudo — une par tour où il n'est pas
     * joker, deux si l'un de ses duels a été annulé puis rejoué. C'est à
     * l'appelant de dire combien il en attend.
     */
    private function cardsOf(Crawler $crawler, string $nickname): Crawler
    {
        return $crawler->filter('.grid-duel')
            ->reduce(static fn (Crawler $duel): bool => \str_contains($duel->text(), $nickname));
    }

    /** Les cartes des duels où ce pseudo ne joue pas — le complément exact. */
    private function cardsOtherThan(Crawler $crawler, string $nickname): Crawler
    {
        return $crawler->filter('.grid-duel')
            ->reduce(static fn (Crawler $duel): bool => !\str_contains($duel->text(), $nickname));
    }

    /** Le duel où joue ce pseudo, dans ce tour. */
    private function duelOf(Round $round, string $nickname): Duel
    {
        foreach ($round->getDuels() as $duel) {
            if ($nickname === $duel->getParticipantA()->getNickname() || $nickname === $duel->getParticipantB()?->getNickname()) {
                return $duel;
            }
        }

        self::fail(\sprintf('%s ne joue dans aucun duel de ce tour.', $nickname));
    }

    private function playedDuelOf(Round $round): Duel
    {
        foreach ($round->getDuels() as $duel) {
            if (!$duel->isJoker()) {
                return $duel;
            }
        }

        self::fail('Le tour n\'a pas de duel joué.');
    }

    /** Le nom du jeu qu'un tour porte, tel que la salle le lit. */
    private function gameNameOf(Round $round): string
    {
        foreach (self::getContainer()->get(CatalogueReaderInterface::class)->forDuels($round->getEvent()) as $game) {
            if ($game->id->equals($round->getGameId())) {
                return $game->name;
            }
        }

        self::fail('Le jeu du tour a quitté le catalogue.');
    }

    private function publishARound(): Round
    {
        $event = $this->participant('Alice')->getEvent();

        // La salle est au complet : le commissaire lance la partie, sans quoi
        // il n'y a ni tour ni marché (MVP-19b, #96).
        self::startTheGame($event);

        return self::getContainer()->get(PublishRound::class)(
            $event,
            self::getContainer()->get(GenerateRound::class)($event),
        );
    }

    private function threePlayers(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->joins('Chloé');
    }

    /**
     * Un effectif pair : deux duels, chacun son marché, et pas de joker — le
     * lecteur joue dans exactement un des deux. C'est ce qui rend lisibles, sur
     * un seul rendu, la carte qui l'implique et celle qui ne l'implique pas.
     */
    private function fourPlayers(): void
    {
        $this->threePlayers();
        $this->joins('Diane');
    }

    private function participant(string $nickname): Participant
    {
        $participant = self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Participant::class)
            ->findOneBy(['nicknameKey' => Nickname::fromString($nickname)->key]);

        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }

    private function url(): string
    {
        return '/e/'.$this->code.'/round';
    }

    private function opens(string $nickname): Crawler
    {
        $jar = $this->client->getCookieJar();
        $jar->clear();

        foreach ($this->phones[$nickname] as $cookie) {
            $jar->set($cookie);
        }

        $crawler = $this->client->request('GET', $this->url());

        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function joins(string $nickname, string $role = 'player'): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'nickname' => $nickname,
            'avatar' => Avatars::next(),
            'role' => $role,
        ]);
        $this->client->followRedirect();

        self::assertResponseIsSuccessful();

        $this->phones[$nickname] = $this->client->getCookieJar()->all();
    }
}
