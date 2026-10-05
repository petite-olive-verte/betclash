<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\Bet;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Betting\Service\PlaceBet;
use App\Module\Betting\Service\WithdrawBet;
use App\Module\Core\Domain\MasterView;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Entity\Participant;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Service\GenerateRound;
use App\Module\Duels\Service\PublishRound;
use App\Module\Duels\Service\RecordLeg;
use App\Tests\Support\Avatars;
use App\Tests\Support\SpyHub;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * L'écran maître au-delà du lobby (MVP-18, artboards « Maître · Grille du
 * tour », « Maître · Duel en cours » et « Maître · Classement »).
 *
 * Une seule route rend les quatre vues : c'est le seam le plus haut où
 * s'observe la composition de l'écran. Ce qu'on vérifie est ce que la salle
 * lit du fond de la pièce — qui joue, à quelle cote, où en est le score, qui
 * mène — et surtout ce que le mur **n'affiche pas** quand la donnée n'existe
 * pas : une cote inventée sur un marché réglé, un joker projeté sans
 * adversaire, un classement vide qui ferait croire à une panne.
 */
final class MasterScreenTest extends WebTestCase
{
    use StartsTheGame;

    /** Le jeton de l'écran maître, tel que `.env.test` le pose. */
    private const string TOKEN = 'jeton-de-l-ecran-maitre';

    private KernelBrowser $client;

    private string $code;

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

    #[TestDox('Une partie neuve projette le lobby')]
    public function testAFreshEventProjectsTheLobby(): void
    {
        $this->wall();

        self::assertSelectorExists('.invitation__code');
    }

    #[TestDox('La vue « grille » projette les duels du tour, terrain et jeu compris')]
    public function testTheGridViewProjectsTheDuelsOfTheRound(): void
    {
        $this->threePlayers();
        $this->publishARound();
        $this->shows(MasterView::Round);

        $crawler = $this->wall();

        // Le titre porte le jeu du tour : tout le monde y joue, chacun son
        // tour, et les cartes ne le répètent pas (#99).
        self::assertSelectorTextContains('.master-grid__title', 'Tour 1 · ');
        // Trois joueurs : un duel et un joker. Les deux sont sur la grille —
        // elle montre la salle, pas seulement ce sur quoi on parie.
        self::assertCount(2, $crawler->filter('.master-card'));
        self::assertSelectorTextContains('.master-grid', 'Alice');

        // Le duel joker passe comme les autres : il porte son rang dans la file
        // et attend son tour avec les duels annoncés, donc la grille est la
        // file (#99).
        self::assertSame(['Passage 1', 'Passage 2'], $crawler->filter('.master-card__game')->each(
            static fn (Crawler $card): string => $card->text(),
        ));

        // Il a deux camps et un score comme un autre depuis #135, et la carte
        // ne le met plus à part : rien ne le grise, rien ne le distingue que la
        // mention à côté du pseudo qui tient le joker (récit 17).
        self::assertSelectorTextContains('.master-grid', '(joker)');
        self::assertSame(
            ['vs', 'vs'],
            $crawler->filter('.master-card__score')->each(static fn (Crawler $card): string => $card->text()),
        );
    }

    #[TestDox('Sans tour publié, la grille le dit plutôt que de projeter le vide')]
    public function testWithoutAPublishedRoundTheGridSaysSo(): void
    {
        $this->threePlayers();
        $this->shows(MasterView::Round);

        $this->wall();

        self::assertSelectorExists('.master-empty');
    }

    #[TestDox('La vue « duel » projette le score en grand et le rang de chacun')]
    public function testTheDuelViewProjectsTheScoreAndEachPlayersRank(): void
    {
        $this->threePlayers();
        $round = $this->publishARound();
        $duel = $this->playedDuelOf($round);
        self::getContainer()->get(RecordLeg::class)($duel, $duel->getParticipantA(), null);
        $this->shows(MasterView::Duel);

        $this->wall();

        self::assertSelectorTextContains('.master-duel__score', '1 – 0');
        $opponent = $duel->getParticipantB();
        self::assertInstanceOf(Participant::class, $opponent);
        self::assertSelectorTextContains('.master-duel', $duel->getParticipantA()->getNickname());
        self::assertSelectorTextContains('.master-duel', $opponent->getNickname());
    }

    #[TestDox('La grande carte nomme le camp qui tient le joker')]
    public function testTheBigCardNamesTheCampHoldingTheJoker(): void
    {
        $this->threePlayers();
        $round = $this->publishARound();

        $joker = null;

        foreach ($round->getDuels() as $duel) {
            if ($duel->isJoker()) {
                $joker = $duel;
            }
        }

        self::assertInstanceOf(Duel::class, $joker);

        $holder = $joker->getJoker();
        self::assertInstanceOf(Participant::class, $holder);

        $this->shows(MasterView::Duel, $joker);
        $this->wall();

        // Le duel joker se projette comme un autre (récit 17), mais la salle
        // doit lire qu'un des deux camps joue sans enjeu. C'est le **visage**
        // qu'on regarde, et non le bandeau des cotes en dessous : celui-là
        // porte déjà le libellé que Betting a figé, et l'écran ne peut pas dire
        // deux choses différentes du même joueur.
        $names = $this->client->getCrawler()->filter('.master-face__name')->each(
            static fn (Crawler $face): string => \trim($face->text()),
        );

        self::assertContains($holder->getNickname().' (joker)', $names);
    }

    #[TestDox('La vue « duel » projette une cinquième manche, sans plafond codé en dur')]
    public function testTheDuelViewProjectsAFifthLegWithoutAHardCodedCeiling(): void
    {
        $this->threePlayers();
        $round = $this->publishARound();
        $duel = $this->playedDuelOf($round);
        $alice = $duel->getParticipantA();
        $bob = $duel->getParticipantB();
        self::assertInstanceOf(Participant::class, $bob);

        // Un duel mené à 3–2 : le mur doit suivre les cinq manches que le
        // format de l'édition autorise (#134), et non s'arrêter à trois.
        $recordLeg = self::getContainer()->get(RecordLeg::class);

        foreach ([$alice, $bob, $alice, $bob, $alice] as $leg) {
            $recordLeg($duel, $leg, $leg);
        }

        // Le duel est épinglé : réglé, il passerait derrière le duel joker du
        // même tour, qui est annoncé et projetable comme un autre (#135). Ce
        // qu'on regarde ici est le score à cinq manches, pas l'élection.
        $this->shows(MasterView::Duel, $duel);

        $this->wall();

        self::assertSelectorTextContains('.master-duel__score', '3 – 2');
    }

    #[TestDox('La vue « duel » suit le duel que le desk a épinglé')]
    public function testTheDuelViewFollowsTheDuelPinnedFromTheDesk(): void
    {
        $this->threePlayers();
        $first = $this->playedDuelOf($this->publishARound());
        $second = $this->playedDuelOf($this->publishARound());
        $this->shows(MasterView::Duel, $first);

        $this->wall();

        self::assertSelectorExists('#master-duel-'.$first->getId()->toRfc4122());
        self::assertSelectorNotExists('#master-duel-'.$second->getId()->toRfc4122());
    }

    #[TestDox('Le vidéoprojecteur rallumé retrouve le verdict tenu, et son vainqueur')]
    public function testTheRebootedProjectorFindsTheHeldVerdictAndItsWinner(): void
    {
        $this->threePlayers();
        $round = $this->publishARound();
        $played = $this->playedDuelOf($round);

        $this->settle($played);

        // Aucun geste au desk : la confirmation a tout écrit sur la partie,
        // donc un mur qui recharge à froid retrouve le verdict (#146).
        $crawler = $this->wall();

        self::assertSelectorExists('#master-duel-'.$played->getId()->toRfc4122());
        self::assertCount(1, $crawler->filter('.master-face--winner'));
    }

    #[TestDox("Sans duel projetable, la vue duel le dit plutôt que d'afficher un mur vide")]
    public function testWithoutAProjectableDuelTheDuelViewSaysSo(): void
    {
        $this->threePlayers();
        $this->shows(MasterView::Duel);

        $this->wall();

        self::assertSelectorExists('.master-empty');
    }

    #[TestDox('Le marché ouvert projette ses cotes, sa barre et les dernières mises')]
    public function testTheOpenMarketProjectsItsOddsItsBarAndTheLastStakes(): void
    {
        $this->threePlayers();
        $round = $this->publishARound();
        $duel = $this->playedDuelOf($round);
        $this->betsOn($duel, 'Zoé', 12);
        $this->shows(MasterView::Duel, $duel);

        $crawler = $this->wall();

        self::assertSelectorExists('.master-odds__camp');
        self::assertSelectorExists('.master-bar__fill');
        self::assertSelectorTextContains('.master-feed', 'Zoé');
        self::assertSelectorTextContains('.master-feed', '12');
        // Deux camps, deux cotes : la salle lit les deux côtés du marché.
        self::assertCount(2, $crawler->filter('.master-odds__camp'));
    }

    #[TestDox("Un marché réglé ne projette aucune cote : la cagnotte n'en dit plus rien")]
    public function testASettledMarketProjectsNoOdds(): void
    {
        $this->threePlayers();
        $round = $this->publishARound();
        $duel = $this->playedDuelOf($round);
        $this->betsOn($duel, 'Zoé', 12);
        $this->settle($duel);
        $this->shows(MasterView::Duel, $duel);

        $this->wall();

        // La cagnotte est la somme des mises encore posées ; réglée, il n'en
        // reste que l'amorce de la maison, et « 2,00 » serait un mensonge.
        self::assertSelectorNotExists('.master-odds__camp');
        self::assertSelectorTextContains('.master-duel__settlement', 'parieur');
    }

    #[TestDox('Une mise retirée quitte le bandeau des dernières mises')]
    public function testAWithdrawnStakeLeavesTheFeed(): void
    {
        $this->threePlayers();
        $round = $this->publishARound();
        $duel = $this->playedDuelOf($round);
        $bet = $this->betsOn($duel, 'Zoé', 12);
        self::getContainer()->get(WithdrawBet::class)($bet, $this->participant('Zoé'));
        $this->shows(MasterView::Duel, $duel);

        $this->wall();

        self::assertSelectorNotExists('.master-feed__item');
    }

    #[TestDox('La vue « classement » projette les dix premiers')]
    public function testTheRankingViewProjectsTheTopTen(): void
    {
        $this->threePlayers();
        $duel = $this->playedDuelOf($this->publishARound());
        $this->settle($duel);
        $this->shows(MasterView::Ranking);

        $crawler = $this->wall();

        self::assertSelectorExists('#master-ranking');
        self::assertGreaterThan(0, $crawler->filter('.master-rank')->count());
        self::assertSelectorTextContains('#master-ranking', $duel->getParticipantA()->getNickname());
    }

    #[TestDox('Au-delà de dix, le mur montre les dix premiers et dit combien il en cache')]
    public function testBeyondTenTheWallShowsTheTopTenAndSaysHowManyItHides(): void
    {
        // Douze joueurs : l'appariement les fait tous entrer au classement dès
        // qu'un duel est réglé, et douze lignes géantes ne tiennent pas sur un
        // 1080p (doc/15-maquettes.md §3).
        foreach (['Alice', 'Bob', 'Chloé', 'David', 'Emma', 'Farid', 'Gaëlle', 'Hugo', 'Inès', 'Jonas', 'Kenza', 'Léo'] as $nickname) {
            $this->joins($nickname);
        }
        $this->client->getCookieJar()->clear();

        $duel = $this->playedDuelOf($this->publishARound());
        $this->settle($duel);
        $this->shows(MasterView::Ranking);

        $crawler = $this->wall();

        self::assertCount(10, $crawler->filter('.master-rank'));
        self::assertSelectorTextContains('.master-grid__meta', 'Les 10 premiers sur 12');
    }

    #[TestDox('Un classement vide le dit plutôt que de laisser croire à une panne')]
    public function testAnEmptyRankingSaysSo(): void
    {
        $this->threePlayers();
        $this->shows(MasterView::Ranking);

        $this->wall();

        self::assertSelectorExists('.master-empty');
    }

    private function settle(Duel $duel): void
    {
        $recordLeg = self::getContainer()->get(RecordLeg::class);

        while (!$duel->isDecided()) {
            $recordLeg($duel, $duel->getParticipantA(), null);
        }
    }

    private function betsOn(Duel $duel, string $nickname, int $amount): Bet
    {
        $market = self::getContainer()->get(MarketRepository::class)
            ->findOneBySubject(SubjectType::Duel, $duel->getId(), MarketKind::Winner);

        self::assertInstanceOf(Market::class, $market);

        return self::getContainer()->get(PlaceBet::class)(
            $this->participant($nickname),
            $market->getOutcomes()[0],
            $amount,
        );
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

    private function shows(MasterView $view, ?Duel $duel = null): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $event = $this->participant('Alice')->getEvent();
        if (null === $duel) {
            $event->project($view);
        } else {
            $event->follow($duel->getId());
        }

        $entityManager->flush();
        $entityManager->clear();
    }

    private function wall(): Crawler
    {
        $crawler = $this->client->request('GET', '/e/'.$this->code.'/master?t='.self::TOKEN);

        self::assertResponseIsSuccessful();

        return $crawler;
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

    /**
     * Trois joueurs — donc un duel et un joker — plus une spectatrice, qui ne
     * sera jamais appariée : c'est elle qui parie, quel que soit l'appariement
     * du jour. Personne ne mise sur son propre duel
     * (doc/06-paris-et-cotes.md §5).
     */
    private function threePlayers(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->joins('Chloé');
        $this->joins('Zoé', 'spectator');
        $this->client->getCookieJar()->clear();
    }

    private function participant(string $nickname): Participant
    {
        $participant = self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Participant::class)
            ->findOneBy(['nicknameKey' => Nickname::fromString($nickname)->key]);

        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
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
    }
}
