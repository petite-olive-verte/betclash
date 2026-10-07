<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Admin\Service\ApplyPenalty;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\OutcomeDraft;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Entity\Outcome;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Service\OpenMarket;
use App\Module\Betting\Service\PlaceBet;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Duels\Service\GenerateRound;
use App\Module\Duels\Service\PublishRound;
use App\Module\Duels\Service\RecordLeg;
use App\Module\Games\Domain\GameFormat;
use App\Module\Games\Entity\Game;
use App\Module\Games\Repository\GameRepository;
use App\Module\Games\Service\CastVote;
use App\Shared\Realtime\Topic;
use App\Tests\Support\Avatars;
use App\Tests\Support\RevealsTheTitles;
use App\Tests\Support\SpyHub;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Uid\Uuid;

/**
 * La page « Classements » du téléphone (MVP-17, artboard « Joueur ·
 * Classements »).
 *
 * Le rangement du classement des parieurs a son test sans base
 * (`tests/Unit/Module/Betting/Domain/BettorRankingTest.php`) ; ce qu'on
 * regarde ici est ce qui tient au livre de comptes — **qui** y figure, et qui
 * n'y figure pas.
 */
final class PlayerRankingTest extends WebTestCase
{
    use RevealsTheTitles;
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

    #[TestDox("Sans session, la page renvoie vers l'entrée par code")]
    public function testWithoutASessionThePageSendsBackToTheCodeEntry(): void
    {
        $this->client->request('GET', $this->url());

        self::assertResponseRedirects('/j/'.$this->code);
    }

    #[TestDox('Le classement individuel porte les joueurs, du premier au dernier')]
    public function testTheIndividualRankingCarriesThePlayers(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->settleADuel();

        $this->opens('Alice');

        self::assertSelectorExists('#player-board-individual');
        self::assertSelectorTextContains('#player-board-individual', 'Alice');
        self::assertSelectorTextContains('#player-board-individual', 'Bob');
    }

    #[TestDox('Un classement à la fois, choisi par des pastilles ; l\'individuel par défaut')]
    public function testOneRankingAtATimeChosenByPills(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');

        $this->opens('Alice', 'nimporte');

        self::assertSelectorTextSame('.pills__pill--on', 'Individuel');
        self::assertSelectorTextContains('.pills', 'Parieurs');
        // Le samedi, ni équipes ni créateurs : pas de pastille morte.
        self::assertSelectorTextNotContains('.pills', 'Équipes');
        self::assertSelectorNotExists('#player-board-bettor');
    }

    #[TestDox('Le classement recalculé part aussi en cartes, pour les téléphones')]
    public function testTheRecomputedRankingAlsoLeavesAsCards(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        SpyHub::forget();
        $this->settleADuel();

        $pushed = \implode('', \array_map(
            static fn ($update): string => $update->getData(),
            SpyHub::on(Topic::ranking($this->freshEvent()->getId())),
        ));

        self::assertStringContainsString('target="player-board-individual"', $pushed);
        self::assertStringContainsString('board-list__row', $pushed);
    }

    #[TestDox('Une pénalité se lit à côté des points, et pas seulement dans le total')]
    public function testAPenaltyIsReadNextToThePointsNotOnlyInTheTotal(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->settleADuel();
        $this->penalises('Alice');

        $this->opens('Alice');

        // Alice gagne 3–0, soit 4 points ; la sanction lui en reprend 3, et
        // la salle doit voir les deux nombres — un « 1 » seul n'explique rien
        // (doc/12-glossaire.md : la pénalité est publique).
        self::assertSelectorTextContains('#player-board-individual', '−3');
    }

    #[TestDox('Un spectateur qui a parié figure au classement des parieurs')]
    public function testASpectatorWhoHasBetAppearsInTheBettorRanking(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->joins('Chloé', 'spectator');
        $this->bets('Chloé', 'Alice', 10);

        $this->opens('Alice', 'bettor');

        self::assertSelectorTextContains('#player-board-bettor', 'Chloé');
    }

    #[TestDox("Un joueur qui n'a pas parié ne figure pas au classement des parieurs")]
    public function testAPlayerWhoHasNotBetDoesNotAppearInTheBettorRanking(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->joins('Chloé', 'spectator');
        $this->bets('Chloé', 'Alice', 10);

        $this->opens('Alice', 'bettor');

        self::assertSelectorTextNotContains('#player-board-bettor', 'Bob');
    }

    #[TestDox('La mise encore en jeu est comptée comme une perte, pas comme un gain')]
    public function testTheStakeStillInPlayCountsAsALoss(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->joins('Chloé', 'spectator');
        $this->bets('Chloé', 'Alice', 10);

        $this->opens('Chloé', 'bettor');

        self::assertSelectorTextContains('#player-board-bettor', '−10');
    }

    #[TestDox('Ma ligne est épinglée en haut de chaque classement')]
    public function testMyLineIsPinnedAtTheTopOfEachRanking(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->joins('Chloé', 'spectator');
        $this->bets('Chloé', 'Alice', 10);

        $this->opens('Chloé', 'bettor');

        self::assertSelectorTextContains('#pinned-bettor', 'Chloé');
    }

    #[TestDox('Sans un seul pari, une phrase remplace ma ligne épinglée')]
    public function testWithoutASingleBetASentenceReplacesMyPinnedLine(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');

        $this->opens('Alice', 'bettor');

        self::assertSelectorTextContains('#pinned-bettor', "Tu n'as pas encore parié");
    }

    #[TestDox("La maison n'entre pas au classement des parieurs")]
    public function testTheHouseDoesNotEnterTheBettorRanking(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->joins('Chloé', 'spectator');
        $this->bets('Chloé', 'Alice', 10);

        $this->opens('Alice', 'bettor');

        // L'amorce de la maison est une écriture sans participant : une somme
        // groupée dessus serait une ligne fantôme en tête du classement.
        self::assertSelectorTextNotContains('#player-board-bettor', 'maison');
        self::assertSelectorCount(1, '#player-board-bettor .board-list__row');
    }

    #[TestDox("Sans un scrutin dépouillé, le classement des créateurs n'est pas là")]
    public function testWithoutATalliedBallotTheCreatorRankingIsNotThere(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');

        $this->opens('Alice', 'creator');

        // Ni l'onglet, ni le classement : la page retombe sur l'individuel.
        self::assertSelectorNotExists('#player-board-creator');
        self::assertSelectorTextNotContains('.pills', 'Créateurs');
        self::assertSelectorExists('#player-board-individual');
    }

    #[TestDox('Le scrutin encore ouvert ne montre rien : les votes en cours ne se lisent pas')]
    public function testTheStillOpenBallotShowsNothing(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->sponsors('Bob', 'Ricochets de bouchon');
        $this->votesFor('Alice', 'Ricochets de bouchon', close: false);

        $this->opens('Alice', 'creator');

        // Ni l'onglet, ni le classement : la page retombe sur l'individuel.
        self::assertSelectorNotExists('#player-board-creator');
        self::assertSelectorTextNotContains('.pills', 'Créateurs');
        self::assertSelectorExists('#player-board-individual');
    }

    #[TestDox('Le parrain du jeu voté entre au classement des créateurs')]
    public function testTheSponsorOfTheVotedGameEntersTheCreatorRanking(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->sponsors('Bob', 'Ricochets de bouchon');
        $this->votesFor('Alice', 'Ricochets de bouchon');
        $this->revealsTheBestCreator();

        $this->opens('Alice', 'creator');

        self::assertSelectorTextContains('#player-board-creator', 'Bob');
        // Une première place vaut trois points (doc/12-glossaire.md).
        self::assertSelectorTextContains('#player-board-creator', '3');
    }

    #[TestDox("Le parrain d'un jeu que personne n'a voté n'y figure pas")]
    public function testTheSponsorOfAGameNobodyVotedForIsNotThere(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->sponsors('Bob', 'Ricochets de bouchon');
        $this->sponsors('Alice', 'Course en sac');
        $this->votesFor('Alice', 'Ricochets de bouchon');
        $this->revealsTheBestCreator();

        $this->opens('Bob', 'creator');

        self::assertSelectorTextNotContains('#player-board-creator', 'Alice');
    }

    /**
     * Le classement des créateurs nomme le parrain du jeu élu : il attend que
     * la cérémonie révèle le titre Meilleur créateur (#255).
     */
    private function revealsTheBestCreator(): void
    {
        self::revealUpTo($this->freshEvent(), 'best_creator');
    }

    /** Un jeu proposé par un participant, et validé : son parrain existe. */
    private function sponsors(string $nickname, string $name): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $game = new Game(
            $this->freshEvent(),
            $name,
            'Un bouchon, un seau.',
            'Trois lancers chacun.',
            'Le plus de ricochets.',
            GameFormat::Duel,
            5,
            $this->participant($nickname),
        );
        $game->approve();
        $entityManager->persist($game);
        $entityManager->flush();
    }

    /** Le programme jusqu'au scrutin, un bulletin, et — au choix — la clôture. */
    private function votesFor(string $voter, string $name, bool $close = true): void
    {
        $event = $this->freshEvent();
        $phases = self::getContainer()->get(ChangePhase::class);

        if (EventStatus::Running !== $event->getStatus()) {
            $phases->start($event);
        }

        while (PhaseKind::Vote !== $event->getActivePhase()?->getKind()) {
            $phases->next($event);
        }

        $phase = $event->getActivePhase();
        self::assertInstanceOf(Phase::class, $phase);

        $game = self::getContainer()->get(GameRepository::class)->findOneBy(['event' => $event, 'name' => $name]);
        self::assertInstanceOf(Game::class, $game);

        self::getContainer()->get(CastVote::class)($phase, $this->participant($voter), [$game->getId()->toRfc4122()]);

        if ($close) {
            $phases->next($event);
        }
    }

    /** La sanction de référence du commissaire, posée par le service réel. */
    private function penalises(string $nickname): void
    {
        $participant = $this->participant($nickname);

        self::getContainer()->get(ApplyPenalty::class)(
            $participant,
            -3,
            0,
            'Match arrangé.',
            $participant,
        );
    }

    private function freshEvent(): Event
    {
        $event = self::getContainer()->get(EventRepository::class)->findOneByJoinCode(JoinCode::fromString($this->code));
        self::assertInstanceOf(Event::class, $event);

        return $event;
    }

    private function settleADuel(): void
    {
        $event = $this->participant('Alice')->getEvent();

        // La salle est au complet : le commissaire lance la partie, sans quoi
        // il n'y a ni tour ni marché (MVP-19b, #96).
        self::startTheGame($event);
        $round = self::getContainer()->get(PublishRound::class)(
            $event,
            self::getContainer()->get(GenerateRound::class)($event),
        );
        $duel = $round->getDuels()[0];
        $recordLeg = self::getContainer()->get(RecordLeg::class);

        for ($leg = 0; $leg < $duel->getLegsToWin(); ++$leg) {
            $recordLeg($duel, $duel->getParticipantA(), null);
        }
    }

    private function bets(string $bettor, string $on, int $amount): void
    {
        // Aucun guichet n'ouvre avant le lancement (MVP-19b, #96).
        self::startTheGame($this->participant($on)->getEvent());

        $market = self::getContainer()->get(OpenMarket::class)(
            $this->participant($on)->getEvent(),
            SubjectType::Duel,
            Uuid::v7(),
            MarketKind::Winner,
            [
                OutcomeDraft::player($on, $this->participant($on)->getId()),
                OutcomeDraft::player('Bob', $this->participant('Bob')->getId()),
            ],
        );

        self::getContainer()->get(PlaceBet::class)(
            $this->participant($bettor),
            $this->outcomeOf($market, $on),
            $amount,
        );
    }

    private function outcomeOf(Market $market, string $label): Outcome
    {
        foreach ($market->getOutcomes() as $outcome) {
            if ($label === $outcome->getLabel()) {
                return $outcome;
            }
        }

        self::fail(\sprintf('Le marché n\'a pas de camp « %s ».', $label));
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
        return '/e/'.$this->code.'/rankings';
    }

    /** Le classement de ce téléphone, sur l'onglet demandé (#189). */
    private function opens(string $nickname, string $tab = 'individual'): void
    {
        $jar = $this->client->getCookieJar();
        $jar->clear();

        foreach ($this->phones[$nickname] as $cookie) {
            $jar->set($cookie);
        }

        $this->client->request('GET', $this->url().'?tab='.$tab);

        self::assertResponseIsSuccessful();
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
