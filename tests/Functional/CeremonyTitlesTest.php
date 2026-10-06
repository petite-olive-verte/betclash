<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Duels\Contract\RankingReaderInterface;
use App\Module\Duels\Service\GenerateRound;
use App\Module\Duels\Service\PublishRound;
use App\Module\Duels\Service\RecordLeg;
use App\Module\Games\Domain\GameFormat;
use App\Module\Games\Entity\Game;
use App\Module\Games\Service\CastVote;
use App\Module\Teams\Domain\TeamMatchStatus;
use App\Module\Teams\Repository\TeamMatchRepository;
use App\Module\Teams\Service\ComposeTeams;
use App\Module\Teams\Service\RecordTeamMatchLeg;
use App\Module\Titles\Contract\CeremonyReaderInterface;
use App\Module\Titles\Domain\ScoreLabel;
use App\Module\Titles\Domain\TitleStatus;
use App\Module\Titles\Event\TitleComputed;
use App\Module\Titles\Repository\TitleRepository;
use App\Module\Titles\Service\ComputeTitles;
use App\Tests\Support\Avatars;
use App\Tests\Support\PublishesTeamRounds;
use App\Tests\Support\SpyBus;
use App\Tests\Support\SpyHub;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Le calcul des cinq titres à l'ouverture de la cérémonie (MVP-24,
 * doc/03-flow-partie.md §8).
 *
 * On observe ce que le service laisse derrière lui — les titres tels que le
 * mur les lira — plutôt que les colonnes qu'il écrit.
 */
final class CeremonyTitlesTest extends WebTestCase
{
    use PublishesTeamRounds;

    private KernelBrowser $client;

    private string $code;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        SpyHub::forget();
        SpyBus::forget();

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

        // Cinq joueurs : il en faut au moins quatre pour que des équipes se
        // forment et que l'équipe championne ait un candidat (#137, #233).
        foreach (['Alice', 'Bob', 'Chloé', 'David', 'Eva'] as $nickname) {
            $this->joins($nickname);
            $this->client->getCookieJar()->clear();
        }
    }

    private function joins(string $nickname): void
    {
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'nickname' => $nickname,
            'avatar' => Avatars::next(),
            'role' => 'player',
        ]);
        $this->client->followRedirect();
    }

    #[TestDox('Ouvrir la cérémonie calcule les cinq titres, dans leur ordre de révélation')]
    public function testOpeningTheCeremonyComputesTheFiveTitlesInRevealOrder(): void
    {
        $this->opensTheCeremony();

        $titles = self::getContainer()->get(CeremonyReaderInterface::class)->titles($this->event());

        self::assertSame(
            ['duel_champion', 'team_champion', 'best_bettor', 'best_creator', 'absolute_champion'],
            \array_map(static fn ($title) => $title->key, $titles),
        );
        self::assertSame([1, 2, 3, 4, 5], \array_map(static fn ($title) => $title->position, $titles));
    }

    #[TestDox("Un titre que personne n'a mérité est calculé quand même, sans vainqueur")]
    public function testATitleNobodyEarnedIsStillComputedWithoutAWinner(): void
    {
        $this->opensTheCeremony();

        $titles = self::getContainer()->get(CeremonyReaderInterface::class)->titles($this->event());
        $creator = $this->titleNamed($titles, 'best_creator');

        // Aucun scrutin n'a été dépouillé : personne n'a de voix, et le
        // classement des créateurs est vide. Le titre existe pourtant, prêt à
        // être révélé « non décerné ».
        self::assertFalse($creator->isAwarded());
        self::assertNull($creator->winner());
        self::assertSame([], $creator->standings);
    }

    #[TestDox('Le champion des duels est le premier du classement individuel')]
    public function testTheDuelChampionIsTheFirstOfTheIndividualRanking(): void
    {
        $this->opensTheCeremony();

        $titles = self::getContainer()->get(CeremonyReaderInterface::class)->titles($this->event());
        $champion = $this->titleNamed($titles, 'duel_champion');

        self::assertTrue($champion->isAwarded());
        $winner = $champion->winner();

        self::assertNotNull($winner);
        self::assertSame(1, $winner->rank);
        self::assertContains($winner->name, ['Alice', 'Bob', 'Chloé', 'David']);
    }

    #[TestDox('Le champion absolu montre les quatre rangs qui font sa somme')]
    public function testTheAbsoluteChampionShowsTheFourRanksBehindItsSum(): void
    {
        $this->opensTheCeremony();

        $titles = self::getContainer()->get(CeremonyReaderInterface::class)->titles($this->event());
        $absolute = $this->titleNamed($titles, 'absolute_champion');

        $winner = $absolute->winner();

        self::assertNotNull($winner);
        self::assertMatchesRegularExpression(
            '/^somme \d+ · duels \d+ · équipe \d+ · paris \d+ · créateurs \d+$/u',
            $winner->detail,
        );
    }

    #[TestDox('Le champion absolu fige tous les joueurs, chacun avec sa place et son score dans chaque trophée, et son total')]
    public function testTheAbsoluteChampionFreezesEveryPlayerWithPlaceAndScoreInEachTrophyAndTotal(): void
    {
        // Six joueurs : un de plus que le podium des autres titres.
        $this->joins('Fanny');
        $this->client->getCookieJar()->clear();
        $this->sponsors('Bob', 'Ricochets de bouchon');
        $this->opensTheCeremony(withATeamMatch: true, voting: ['Alice' => 'Ricochets de bouchon']);

        $standings = $this->rowNamed('absolute_champion')->getStandings();
        $points = [];

        foreach (self::getContainer()->get(RankingReaderInterface::class)->individual($this->event()) as $player) {
            $points[$player->nickname] = $player->points;
        }

        self::assertCount(6, $standings);

        $columns = [];

        foreach ($standings as $standing) {
            self::assertSame(['duels', 'team', 'bettors', 'creators'], \array_column($standing->breakdown, 'trophy'));
            self::assertSame(\array_sum(\array_column($standing->breakdown, 'rank')), $standing->total);
            self::assertSame(ScoreLabel::points($points[$standing->name], short: true), $standing->breakdown[0]['score']);
            $columns[$standing->name] = $standing->breakdown;
        }

        // Alice est capitaine : son équipe a joué. Bob a apporté le jeu élu.
        self::assertFalse($columns['Alice'][1]['absent']);
        self::assertMatchesRegularExpression('/^\d+ pts?$/', (string) $columns['Alice'][1]['score']);
        self::assertFalse($columns['Bob'][3]['absent']);
        self::assertMatchesRegularExpression('/^\d+ pts? de vote$/', (string) $columns['Bob'][3]['score']);

        // Chloé n'est dans aucune équipe et n'a rien apporté : elle prend la
        // place attribuée, et sa case le dit.
        self::assertTrue($columns['Chloé'][1]['absent']);
        self::assertNull($columns['Chloé'][1]['score']);
        self::assertTrue($columns['Chloé'][3]['absent']);
        self::assertNull($columns['Chloé'][3]['score']);
    }

    #[TestDox('Recalculer les titres réécrit les mêmes lignes au lieu d\'en ajouter')]
    public function testRecomputingTheTitlesRewritesTheSameRowsInsteadOfAddingMore(): void
    {
        $this->opensTheCeremony();

        (self::getContainer()->get(ComputeTitles::class))($this->event());

        self::assertCount(5, self::getContainer()->get(TitleRepository::class)->ofEvent($this->event()));
    }

    #[TestDox("Aucun titre n'est calculé tant que la cérémonie n'est pas ouverte")]
    public function testNoTitleIsComputedUntilTheCeremonyIsOpened(): void
    {
        self::getContainer()->get(ChangePhase::class)->start($this->event());

        self::assertSame([], self::getContainer()->get(CeremonyReaderInterface::class)->titles($this->event()));
    }

    /**
     * @param list<\App\Module\Titles\Contract\DecoratedTitle> $titles
     */
    private function titleNamed(array $titles, string $key): \App\Module\Titles\Contract\DecoratedTitle
    {
        foreach ($titles as $title) {
            if ($title->key === $key) {
                return $title;
            }
        }

        self::fail(\sprintf('Le titre « %s » n\'a pas été calculé.', $key));
    }

    #[TestDox('Le calcul annonce que les titres sont figés')]
    public function testTheComputationAnnouncesThatTheTitlesAreFrozen(): void
    {
        SpyBus::forget();

        $this->opensTheCeremony();

        self::assertCount(1, SpyBus::of(TitleComputed::class));
    }

    #[TestDox('Chaque titre est calculé, et aucun ne reste en attente')]
    public function testEveryTitleIsComputedAndNoneStaysPending(): void
    {
        $this->opensTheCeremony();

        $statuses = \array_map(
            static fn ($title) => $title->getStatus(),
            self::getContainer()->get(TitleRepository::class)->ofEvent($this->event()),
        );

        self::assertSame(\array_fill(0, 5, TitleStatus::Computed), $statuses);
    }

    #[TestDox('Le vainqueur du champion des duels est figé en base, participant à l\'appui')]
    public function testTheDuelChampionsWinnerIsFrozenInTheDatabaseAsAParticipant(): void
    {
        $this->opensTheCeremony();

        $title = $this->rowNamed('duel_champion');
        $winner = $title->getWinnerParticipant();

        self::assertInstanceOf(Participant::class, $winner);
        self::assertNull($title->getWinnerTeamId());
        self::assertSame($title->getStandings()[0]->name, $winner->getNickname());
    }

    #[TestDox("Le vainqueur de l'équipe championne est une équipe, et pas un participant")]
    public function testTheTeamChampionsWinnerIsATeamAndNotAParticipant(): void
    {
        $this->opensTheCeremony(withATeamMatch: true);

        $title = $this->rowNamed('team_champion');

        self::assertNotNull($title->getWinnerTeamId());
        self::assertNull($title->getWinnerParticipant());
        self::assertSame($title->getWinnerTeamId()->toRfc4122(), $title->getStandings()[0]->teamId);
    }

    #[TestDox("L'équipe championne est figée avec ses joueurs, capitaine en tête, et son bilan")]
    public function testTheChampionTeamIsFrozenWithItsPlayersCaptainFirstAndItsRecord(): void
    {
        $this->opensTheCeremony(withATeamMatch: true);

        $winner = $this->rowNamed('team_champion')->getStandings()[0];

        // Les équipes de ce test n'ont que leur capitaine : `forms()` ne
        // distribue pas les autres joueurs.
        self::assertNotSame([], $winner->members);
        self::assertTrue($winner->members[0]['captain']);
        self::assertContains($winner->members[0]['name'], ['Alice', 'Bob']);
        self::assertSame([], \array_filter(\array_slice($winner->members, 1), static fn (array $member): bool => $member['captain']));
        self::assertSame('1 match gagné sur 1', $winner->record);
    }

    #[TestDox('Le meilleur créateur est figé avec le jeu qui lui vaut ses voix')]
    public function testTheBestCreatorIsFrozenWithTheGameThatEarnedTheVotes(): void
    {
        $this->sponsors('Bob', 'Ricochets de bouchon');
        $this->opensTheCeremony(voting: ['Alice' => 'Ricochets de bouchon']);

        $winner = $this->rowNamed('best_creator')->getStandings()[0];

        self::assertSame('Bob', $winner->name);
        self::assertSame('Ricochets de bouchon', $winner->game);
        self::assertSame([], $winner->members);
    }

    /** Un jeu proposé par un participant, et validé : son parrain existe. */
    private function sponsors(string $nickname, string $name): void
    {
        $event = $this->event();
        $sponsor = self::getContainer()->get(ParticipantRepository::class)->findOneBy(['event' => $event, 'nickname' => $nickname]);
        self::assertInstanceOf(Participant::class, $sponsor);

        $game = new Game($event, $name, 'Un bouchon, un seau.', 'Trois lancers chacun.', 'Le plus de ricochets.', GameFormat::Duel, 5, $sponsor);
        $game->approve();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($game);
        $entityManager->flush();
    }

    /**
     * Le bulletin de chaque votant, posé pendant que le scrutin est ouvert.
     *
     * @param array<string, string> $voting le pseudo du votant, et le jeu qu'il met premier
     */
    private function votes(Event $event, array $voting): void
    {
        $phase = $event->getActivePhase();
        self::assertInstanceOf(Phase::class, $phase);

        foreach ($voting as $voter => $name) {
            $participant = self::getContainer()->get(ParticipantRepository::class)->findOneBy(['event' => $event, 'nickname' => $voter]);
            $game = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Game::class)->findOneBy(['event' => $event, 'name' => $name]);

            self::assertInstanceOf(Participant::class, $participant);
            self::assertInstanceOf(Game::class, $game);

            self::getContainer()->get(CastVote::class)($phase, $participant, [$game->getId()->toRfc4122()]);
        }
    }

    #[TestDox("Un titre sans candidat n'a de vainqueur ni d'un côté ni de l'autre")]
    public function testATitleWithoutACandidateHasNoWinnerOnEitherSide(): void
    {
        $this->opensTheCeremony();

        $title = $this->rowNamed('best_creator');

        self::assertNull($title->getWinnerParticipant());
        self::assertNull($title->getWinnerTeamId());
    }

    #[TestDox('La cérémonie ne touche pas au ledger : un titre est une distinction')]
    public function testTheCeremonyDoesNotTouchTheLedgerATitleIsADistinction(): void
    {
        $changePhase = self::getContainer()->get(ChangePhase::class);
        $changePhase->start($this->event());
        $this->playsARound();

        $before = $this->ledgerEntries();

        $event = $this->event();

        while (PhaseKind::Ceremony !== $event->getActivePhase()?->getKind()) {
            $changePhase->next($event);
        }

        // doc/01-architecture.md §1 et doc/10-securite.md §2 : la passerelle
        // points/jetons est interdite dans les deux sens, et un titre ne se
        // paie pas.
        self::assertSame($before, $this->ledgerEntries());
    }

    private function ledgerEntries(): int
    {
        return \count(
            self::getContainer()->get(EntityManagerInterface::class)->getRepository(LedgerEntry::class)->findAll(),
        );
    }

    private function rowNamed(string $key): \App\Module\Titles\Entity\Title
    {
        foreach (self::getContainer()->get(TitleRepository::class)->ofEvent($this->event()) as $title) {
            if ($title->getKey()->value === $key) {
                return $title;
            }
        }

        self::fail(\sprintf('Le titre « %s » n\'a pas été calculé.', $key));
    }

    /**
     * Les équipes du dimanche.
     *
     * Deux, menées par les deux premiers entrés : cinq joueurs n'en remplissent
     * pas plus à deux joueurs chacune (#137).
     */
    private function forms(): void
    {
        // L'évènement est relu une seule fois : `event()` vide l'unité de
        // travail, et un capitaine lu avant le vidage reviendrait détaché.
        $event = $this->event();
        $participants = self::getContainer()->get(ParticipantRepository::class);

        $captains = \array_map(
            static function (string $nickname) use ($event, $participants): Participant {
                $captain = $participants->findOneBy(['event' => $event, 'nickname' => $nickname]);

                self::assertInstanceOf(Participant::class, $captain);

                return $captain;
            },
            ['Alice', 'Bob'],
        );

        self::getContainer()->get(ComposeTeams::class)->create($event, $captains);
    }

    #[TestDox('Le classement figé ne garde que le podium, sauf celui du champion absolu')]
    public function testTheFrozenStandingKeepsOnlyThePodiumExceptTheAbsoluteChampion(): void
    {
        $this->joins('Fanny');
        $this->client->getCookieJar()->clear();
        $this->opensTheCeremony();

        $titles = self::getContainer()->get(CeremonyReaderInterface::class)->titles($this->event());

        self::assertCount(5, $this->titleNamed($titles, 'duel_champion')->standings);
        self::assertCount(6, $this->titleNamed($titles, 'absolute_champion')->standings);
    }

    /**
     * Amène la partie jusqu'à sa dernière phase, la remise des prix, en
     * jouant un tour de duels en chemin.
     *
     * Le tour n'est pas décoratif : le classement individuel est un
     * instantané, qui n'existe qu'à partir du premier verdict. Sans lui, quatre
     * des cinq titres seraient vides et le test ne dirait plus rien.
     */
    /**
     * @param array<string, string> $voting les bulletins à poser quand le scrutin s'ouvre
     */
    private function opensTheCeremony(bool $withATeamMatch = false, array $voting = []): void
    {
        $changePhase = self::getContainer()->get(ChangePhase::class);
        $event = $this->event();

        $changePhase->start($event);
        $this->playsARound();

        if ($withATeamMatch) {
            $this->forms();
        }

        $event = $this->event();

        while (PhaseKind::Ceremony !== $event->getActivePhase()?->getKind()) {
            $changePhase->next($event);

            if ($withATeamMatch && PhaseKind::TeamMatches === $event->getActivePhase()?->getKind()) {
                // Les matchs naissent à la publication d'un tour d'équipes,
                // plus à l'activation de la phase (#148).
                self::publishTeamRounds($event);
                $this->settlesATeamMatch();
            }

            if ([] !== $voting && PhaseKind::Vote === $event->getActivePhase()?->getKind()) {
                $this->votes($this->event(), $voting);
            }

            $event = $this->event();
        }
    }

    private function playsARound(): void
    {
        $event = $this->event();
        $round = self::getContainer()->get(PublishRound::class)(
            $event,
            self::getContainer()->get(GenerateRound::class)($event),
        );

        $recordLeg = self::getContainer()->get(RecordLeg::class);

        foreach ($round->getDuels() as $duel) {
            while (!$duel->isDecided()) {
                $recordLeg($duel, $duel->getParticipantA(), null);
            }
        }
    }

    /**
     * Un match d'équipe mené jusqu'au verdict.
     *
     * Le classement par équipe n'existe qu'à partir du premier verdict — sans
     * lui, l'équipe championne n'aurait pas de vainqueur et le test ne dirait
     * rien de la colonne qu'on cherche à observer. Les matchs, eux, sont posés
     * par l'ouverture de la phase du dimanche.
     */
    private function settlesATeamMatch(): void
    {
        $matches = self::getContainer()->get(TeamMatchRepository::class)->ofEvent($this->event());

        self::assertNotSame([], $matches);

        $match = $matches[0];
        $recordLeg = self::getContainer()->get(RecordTeamMatchLeg::class);

        while (TeamMatchStatus::Settled !== $match->getStatus()) {
            $recordLeg($match, $match->getTeamA());
        }
    }

    private function event(): Event
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        $event = self::getContainer()->get(EventRepository::class)->findOneBy([]);

        self::assertInstanceOf(Event::class, $event);

        return $event;
    }
}
