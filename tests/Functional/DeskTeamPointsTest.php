<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\MarketStatus;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Betting\Service\Wallet;
use App\Module\Core\Domain\MasterView;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Games\Contract\ScoringMode;
use App\Module\Games\Domain\GameFormat;
use App\Module\Games\Repository\GameRepository;
use App\Module\Teams\Domain\Exception\InvalidTeamMatch;
use App\Module\Teams\Domain\TeamMatchStatus;
use App\Module\Teams\Domain\TeamRankingRow;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Entity\TeamMember;
use App\Module\Teams\Repository\TeamMatchRepository;
use App\Module\Teams\Repository\TeamRepository;
use App\Module\Teams\Service\RecordTeamMatchLeg;
use App\Module\Teams\Service\RecordTeamMatchPoints;
use App\Module\Teams\Service\TeamStandings;
use App\Tests\Support\Avatars;
use App\Tests\Support\PublishesTeamRounds;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Un match aux points, saisi au desk (#277) : le total de chaque équipe en
 * un geste, le départage à égalité, et ce que le verdict engage.
 *
 * Le jeu d'équipe du tour est réglé « Points » avant la publication, comme
 * l'organisateur le fait à la création de la partie (#276).
 */
final class DeskTeamPointsTest extends WebTestCase
{
    use PublishesTeamRounds;

    private const string PASSWORD = 'change-moi';

    private const string MASTER_TOKEN = 'jeton-de-l-ecran-maitre';

    private KernelBrowser $client;

    private string $code;

    protected function setUp(): void
    {
        $this->client = self::createClient();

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

        foreach (['Alice', 'Malo', 'Zoé', 'Lina'] as $nickname) {
            $this->joins($nickname);
        }

        $this->joins('Olive');
        $this->takesTheDesk();

        $this->composes(['Alice', 'Malo'], ['Zoé', 'Lina']);
        $this->playsTeamGamesOnPoints();
        $this->reachesTheTeamMatchesPhase();
    }

    #[TestDox('Lancée, la feuille d\'un match aux points demande le total de chaque équipe, sans boutons de manche')]
    public function testThePointsSheetAsksForEachTeamTotal(): void
    {
        $this->kicksOff();
        $crawler = $this->client->request('GET', $this->sheet());

        self::assertResponseIsSuccessful();
        self::assertSame(ScoringMode::Points, $this->match()->getScoring());
        self::assertCount(1, $crawler->filter('input[name="score_a"]'));
        self::assertCount(1, $crawler->filter('input[name="score_b"]'));
        self::assertCount(0, $crawler->filter('.tap'));
        self::assertSelectorTextContains('.tally__meta', 'points');
    }

    #[TestDox('23–17 mène d\'abord à l\'écran qui dit ce que le verdict engage, sans rien régler')]
    public function testAScoreLeadsToTheConfirmationScreenFirst(): void
    {
        $this->enters('23', '17');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.verdict__who', 'Équipe Alice gagne');
        self::assertSelectorTextContains('.verdict__score', '23 – 17');
        self::assertSame(TeamMatchStatus::Announced, $this->match()->getStatus());
    }

    #[TestDox('Confirmé, 23–17 règle le match au profit de l\'équipe à 23, marché compris')]
    public function testAConfirmedScoreSettlesTheMatchAndItsMarket(): void
    {
        $this->enters('23', '17', confirm: true);

        self::assertResponseRedirects($this->sheet());
        $match = $this->match();
        self::assertSame(TeamMatchStatus::Settled, $match->getStatus());
        self::assertSame('Équipe Alice', $match->getWinner()?->getName());
        self::assertSame([23, 17], [$match->getScoreA(), $match->getScoreB()]);
        self::assertSame(MarketStatus::Settled, $this->market()->getStatus());

        $this->client->followRedirect();
        self::assertSelectorTextContains('.card__title', 'Équipe Alice gagne');
    }

    #[TestDox('18–18 demande le vainqueur du départage, et ne règle rien sans lui')]
    public function testATieAsksForTheTiebreakWinner(): void
    {
        $this->kicksOff();
        $crawler = $this->enters('18', '18');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'Égalité 18–18 : quelle équipe a gagné le départage ?');
        self::assertCount(2, $crawler->filter('button[name="tiebreak"]'));
        self::assertSame('18', $crawler->filter('input[name="score_a"]')->attr('value'));
        self::assertSame(TeamMatchStatus::Running, $this->match()->getStatus());
    }

    #[TestDox('Au départage, le score reste 18–18 et le vainqueur est l\'équipe du départage')]
    public function testOnTheTiebreakTheScoreStaysAndTheTiebreakWinnerWins(): void
    {
        $this->enters('18', '18', tiebreak: 'Équipe Zoé');
        self::assertSelectorTextContains('.verdict__who', 'Équipe Zoé gagne au départage');

        $this->enters('18', '18', tiebreak: 'Équipe Zoé', confirm: true);

        $match = $this->match();
        self::assertSame('Équipe Zoé', $match->getWinner()?->getName());
        self::assertSame([18, 18], [$match->getScoreA(), $match->getScoreB()]);

        $this->client->request('GET', $this->sheet());
        self::assertSelectorTextContains('.card__title', 'Équipe Zoé gagne au départage');
    }

    #[TestDox('Un total qui n\'est pas un nombre de 0 à 999 se refuse, et la saisie reste')]
    public function testATotalThatIsNotANumberIsRefused(): void
    {
        $this->kicksOff();
        $crawler = $this->enters('vingt', '17');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'Un total s\'écrit en chiffres, de 0 à 999.');
        self::assertSame('vingt', $crawler->filter('input[name="score_a"]')->attr('value'));

        $this->enters('1000', '17');
        self::assertResponseStatusCodeSame(422);
        self::assertSame(TeamMatchStatus::Running, $this->match()->getStatus());
        self::assertSame([0, 0], [$this->match()->getScoreA(), $this->match()->getScoreB()]);
    }

    #[TestDox('Le coup d\'envoi ferme les paris et passe le match en cours, avant toute saisie')]
    public function testTheKickOffClosesTheBetsAndStartsTheMatch(): void
    {
        self::assertSame(MarketStatus::Open, $this->market()->getStatus());

        $this->kicksOff();

        self::assertResponseRedirects($this->sheet());
        self::assertSame(TeamMatchStatus::Running, $this->match()->getStatus());
        self::assertNotSame(MarketStatus::Open, $this->market()->getStatus());

        $crawler = $this->client->request('GET', $this->sheet());
        self::assertCount(0, $crawler->filter('form[action$="/kick-off"]'));
        self::assertCount(1, $crawler->filter('input[name="score_a"]'));
    }

    #[TestDox('Le score saisi après le coup d\'envoi règle le match, et chaque joueur de l\'équipe gagnante touche sa prime')]
    public function testTheWinningTeamPlayersArePaid(): void
    {
        $before = $this->balanceOf('Alice');

        $this->kicksOff();
        $this->enters('23', '17', confirm: true);

        self::assertSame(TeamMatchStatus::Settled, $this->match()->getStatus());
        self::assertSame(
            $before + $this->event()->getRules()->betting->rewards->teamMatchWon,
            $this->balanceOf('Alice'),
        );
    }

    #[TestDox('Un match réglé ne reprend pas de score')]
    public function testASettledMatchTakesNoOtherScore(): void
    {
        $this->enters('23', '17', confirm: true);

        $this->expectException(InvalidTeamMatch::class);
        $this->expectExceptionMessage('ne prend pas de score');

        self::getContainer()->get(RecordTeamMatchPoints::class)($this->match(), 30, 10);
    }

    #[TestDox('Le téléphone d\'un joueur dit le score en points, et la défaite au départage')]
    public function testThePhoneSaysPointsAndTheTiebreak(): void
    {
        $this->enters('18', '18', tiebreak: 'Équipe Zoé', confirm: true);

        // Nina entre : le navigateur devient son téléphone, et elle rejoint
        // l'équipe d'Alice.
        $this->joins('Nina');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new TeamMember($this->team('Équipe Alice'), $this->participant('Nina')));
        $entityManager->flush();

        $this->client->request('GET', '/e/'.$this->code);

        self::assertSelectorTextContains('#ton-match .focus__outcome', 'Ton équipe perd au départage');
        self::assertSelectorTextContains('#ton-match .focus__meta', 'points');
    }

    #[TestDox('Un match aux points ne prend pas de manche')]
    public function testAPointsMatchTakesNoLeg(): void
    {
        $this->expectException(InvalidTeamMatch::class);
        $this->expectExceptionMessage('Ce match ne se joue pas en manches');

        self::getContainer()->get(RecordTeamMatchLeg::class)($this->match(), $this->team('Équipe Alice'));
    }

    #[TestDox('Une victoire aux points vaut le meilleur gain du barème au classement, la différence se compte en points')]
    public function testAWinOnPointsIsWorthTheBestGainOfTheScale(): void
    {
        $this->enters('23', '17', confirm: true);

        $rows = self::getContainer()->get(TeamStandings::class)->rows($this->event());
        $best = $this->event()->getRules()->teams->pointsForAWin();

        self::assertSame(
            [[$best, 1, 6], [0, 0, -6]],
            \array_map(static fn (TeamRankingRow $row): array => [$row->points, $row->wins, $row->legsDiff()], $rows),
        );
    }

    #[TestDox('Le mur montre le score en points, et dit le départage')]
    public function testTheWallShowsTheScoreInPoints(): void
    {
        $this->enters('18', '18', tiebreak: 'Équipe Zoé', confirm: true);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->event()->project(MasterView::TeamMatch);
        $entityManager->flush();
        $entityManager->clear();

        $this->client->request('GET', '/e/'.$this->code.'/master?t='.self::MASTER_TOKEN);

        self::assertSelectorTextContains('.master-duel__score', '18 – 18');
        self::assertSelectorTextContains('.master-duel__legs', 'points · au départage');
    }

    /**
     * Le desk tape les deux totaux, et éventuellement le départage : un `GET`
     * vers l'écran de confirmation (ADR-034). Confirmé, le `POST` qui écrit.
     */
    private function enters(string $scoreA, string $scoreB, ?string $tiebreak = null, bool $confirm = false): Crawler
    {
        $form = ['score_a' => $scoreA, 'score_b' => $scoreB];

        if (null !== $tiebreak) {
            $form['tiebreak'] = $this->team($tiebreak)->getId()->toRfc4122();
        }

        $crawler = $this->client->request('GET', $this->sheet().'/points', $form);

        if (!$confirm) {
            return $crawler;
        }

        // L'appui sur « Confirmer », tel que l'écran le porte : ses champs
        // cachés renvoient les totaux, le départage et le jeton.
        return $this->client->submit($crawler->filter('form[method="post"]')->form());
    }

    private function kicksOff(): void
    {
        $this->client->request('POST', $this->sheet().'/kick-off', ['_csrf_token' => $this->token()]);
    }

    /** L'organisateur règle les jeux d'équipe « Points » avant de lancer (#276). */
    private function playsTeamGamesOnPoints(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        foreach (self::getContainer()->get(GameRepository::class)->catalogue($this->event()) as $game) {
            if (GameFormat::Team === $game->getFormat()) {
                $game->configure(ScoringMode::Points, true);
            }
        }

        $entityManager->flush();
    }

    private function balanceOf(string $nickname): int
    {
        return self::getContainer()->get(Wallet::class)->balance($this->participant($nickname));
    }

    private function match(): TeamMatch
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $matches = self::getContainer()->get(TeamMatchRepository::class)->ofEvent($this->event());
        self::assertCount(1, $matches);

        return $matches[0];
    }

    private function market(): Market
    {
        $market = self::getContainer()->get(MarketRepository::class)
            ->findOneBySubject(SubjectType::TeamMatch, $this->match()->getId(), MarketKind::Winner);
        self::assertInstanceOf(Market::class, $market);

        return $market;
    }

    private function team(string $name): Team
    {
        foreach (self::getContainer()->get(TeamRepository::class)->ofEvent($this->event()) as $team) {
            if ($team->getName() === $name) {
                return $team;
            }
        }

        self::fail(\sprintf('L\'équipe « %s » n\'existe pas.', $name));
    }

    private function sheet(): string
    {
        return '/e/'.$this->code.'/desk/matches/'.$this->match()->getId()->toRfc4122();
    }

    /** Le jeton que la feuille vient de rendre, tel qu'un navigateur le renverrait. */
    private function token(): string
    {
        $value = $this->client->request('GET', $this->sheet())
            ->filter('input[name="_csrf_token"]')->first()->attr('value');
        self::assertIsString($value);

        return $value;
    }

    /**
     * @param list<string> ...$rosters
     */
    private function composes(array ...$rosters): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $seed = 1;

        foreach ($rosters as $roster) {
            $team = null;

            foreach ($roster as $nickname) {
                $player = $this->participant($nickname);
                $team ??= new Team($this->event(), $player, $seed);
                $entityManager->persist($team);
                $entityManager->persist(new TeamMember($team, $player));
            }

            ++$seed;
        }

        $entityManager->flush();
    }

    private function reachesTheTeamMatchesPhase(): void
    {
        $event = $this->event();
        $phases = self::getContainer()->get(ChangePhase::class);
        $phases->start($event);

        while (PhaseKind::TeamMatches !== $event->getActivePhase()?->getKind()) {
            $phases->next($event);
        }

        self::publishTeamRounds($event, withBets: true);
    }

    private function event(): Event
    {
        $event = self::getContainer()->get(EventRepository::class)->findOneBy(['joinCode' => $this->code]);
        self::assertInstanceOf(Event::class, $event);

        return $event;
    }

    private function participant(string $nickname): Participant
    {
        $participant = self::getContainer()->get(ParticipantRepository::class)
            ->findOneBy(['event' => $this->event(), 'nickname' => $nickname]);
        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }

    private function takesTheDesk(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/staff');
        $this->client->submitForm('Entrer comme commissaire', ['password' => self::PASSWORD]);
        $this->client->followRedirect();
    }

    private function joins(string $nickname): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'nickname' => $nickname,
            'avatar' => Avatars::next(),
            'role' => 'player',
        ]);
        $this->client->followRedirect();
    }
}
