<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\MasterView;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Teams\Domain\TeamMatchStatus;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Entity\TeamMember;
use App\Module\Teams\Repository\TeamMatchRepository;
use App\Module\Teams\Service\CancelTeamMatch;
use App\Module\Teams\Service\RecordTeamMatchLeg;
use App\Tests\Support\Avatars;
use App\Tests\Support\PublishesTeamRounds;
use App\Tests\Support\SpyHub;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Le match d'équipe au mur (MVP-22).
 *
 * La vue phare du dimanche : deux équipes face à face, le score en grand, le
 * marché dessous. Elle transpose l'artboard « Maître · Duel en cours », faute
 * d'artboard à elle, et obéit comme les autres à la vue posée par le
 * commissaire — le mur n'a pas un bouton (doc/14-design-brief.md §5.2).
 *
 * Trois équipes, donc trois matchs : de quoi vérifier que le mur suit la
 * salle plutôt qu'un match figé — il passe au suivant dès que celui-ci est
 * réglé ou annulé, et reste sur le dernier verdict quand tout est joué.
 */
final class MasterTeamMatchTest extends WebTestCase
{
    use PublishesTeamRounds;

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

        foreach (['Alice', 'Malo', 'Zoé', 'Lina', 'Théo', 'Nour'] as $nickname) {
            $this->joins($nickname);
        }

        $this->composes(['Alice', 'Malo'], ['Zoé', 'Lina'], ['Théo', 'Nour']);
    }

    #[TestDox('Sans match, le mur le dit au lieu de rester vide')]
    public function testWithoutAMatchTheWallSaysSoInsteadOfStayingBlank(): void
    {
        $this->projects();

        self::assertSelectorTextContains('.master-empty', 'Aucun match');
    }

    #[TestDox('Le mur montre les deux équipes, leur score et leur jeu')]
    public function testTheWallShowsBothTeamsTheirScoreAndTheirGame(): void
    {
        $this->reachesTheTeamMatchesPhase();

        $match = $this->firstMatch();
        $crawler = $this->projects();

        self::assertCount(2, $crawler->filter('.master-face'));
        self::assertSelectorTextContains('.master-match', $match->getTeamA()->getName());
        self::assertSelectorTextContains('.master-match', $match->getTeamB()->getName());
        self::assertSelectorTextContains('.master-duel__score', '0 – 0');
        self::assertSelectorTextContains('.master-duel__round', 'Match 1');
        self::assertSelectorTextContains('.master-duel__game', 'Chamboule-tout');
    }

    #[TestDox('Le mur montre le marché du match sous le score')]
    public function testTheWallShowsTheMatchMarketUnderTheScore(): void
    {
        $this->reachesTheTeamMatchesPhase();
        self::opensTheBets($this->firstMatch());

        $this->projects();

        self::assertSelectorExists('.master-duel__market');
        self::assertSelectorTextContains('.master-duel__badge', 'Paris ouverts');
    }

    #[TestDox('Une manche saisie fait bouger le score du mur, sans qu\'on y touche')]
    public function testARecordedLegMovesTheWallScoreWithoutTouchingIt(): void
    {
        $this->reachesTheTeamMatchesPhase();
        self::opensTheBets($this->firstMatch());
        $this->project(MasterView::TeamMatch);

        $this->records($this->firstMatch());

        $this->projects();

        self::assertSelectorTextContains('.master-duel__score', '1 – 0');
        self::assertSelectorTextContains('.master-duel__badge', 'Paris fermés');
    }

    #[TestDox('Le mur tient le verdict du match réglé, et le rend au coup d\'envoi suivant')]
    public function testTheWallHoldsTheVerdictOfTheSettledMatchAndGivesItBackAtTheNextKickOff(): void
    {
        $this->reachesTheTeamMatchesPhase();

        $this->settles($this->firstMatch());

        $this->projects();

        // Le verdict tient le mur : la salle doit avoir le temps de lire qui a
        // gagné, et c'est « Match suivant » qui tourne la page (#146).
        self::assertSelectorTextContains('.master-duel__round', 'Match 1');

        // Le greffier n'a pas appuyé et la table suivante démarre : le mur ne
        // peut pas rester sur un verdict pendant qu'on joue.
        $this->records($this->roundRobin()[1]);

        $this->projects();

        self::assertSelectorTextContains('.master-duel__round', 'Match 2');
    }

    #[TestDox('Quand tout est joué, le mur reste sur le dernier verdict, camp gagnant doré')]
    public function testWhenEverythingIsPlayedTheWallStaysOnTheLastVerdict(): void
    {
        $this->reachesTheTeamMatchesPhase();
        $last = null;

        foreach ($this->roundRobin() as $match) {
            $this->settles($match);
            $last = $match;
        }

        self::assertInstanceOf(TeamMatch::class, $last);
        $crawler = $this->projects();

        self::assertSelectorTextContains('.master-duel__round', 'Match 3');
        self::assertCount(1, $crawler->filter('.master-face--winner'));
        self::assertStringContainsString(
            $last->getTeamA()->getName(),
            $crawler->filter('.master-face--winner')->text(),
        );
    }

    #[TestDox('Un match annulé quitte le mur')]
    public function testACancelledMatchLeavesTheWall(): void
    {
        $this->reachesTheTeamMatchesPhase();

        self::getContainer()->get(CancelTeamMatch::class)($this->firstMatch(), 'Une équipe est incomplète.');

        $this->projects();

        self::assertSelectorTextNotContains('.master-duel__round', 'Match 1');
        self::assertSelectorTextContains('.master-duel__round', 'Match 2');
    }

    #[TestDox('La vue survit au rechargement du vidéoprojecteur')]
    public function testTheViewSurvivesTheProjectorReboot(): void
    {
        $this->reachesTheTeamMatchesPhase();
        $this->projects();

        // Le mur redémarre : il ne choisit pas sa vue, il relit celle que la
        // partie porte (doc/07-temps-reel.md §6).
        $this->client->request('GET', '/e/'.$this->code.'/master?t='.self::TOKEN);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.master-match');
    }

    /**
     * Le programme jusqu'au dimanche matin : c'est l'activation de la phase
     * qui pose le round robin et ouvre son marché.
     */
    private function reachesTheTeamMatchesPhase(): void
    {
        $event = $this->event();
        $phases = self::getContainer()->get(ChangePhase::class);
        $phases->start($event);

        while (PhaseKind::TeamMatches !== $event->getActivePhase()?->getKind()) {
            $phases->next($event);
        }

        // Le dimanche ne pose plus rien à l'activation : les matchs naissent à
        // la publication d'un tour d'équipes (#148).
        self::publishTeamRounds($event, 3);
    }

    /** Une manche pour le premier camp, comme le greffier la saisit. */
    private function records(TeamMatch $match): void
    {
        self::getContainer()->get(RecordTeamMatchLeg::class)($match, $match->getTeamA());
    }

    /** Le match joué jusqu'au verdict, gagné par son premier camp. */
    private function settles(TeamMatch $match): void
    {
        while (TeamMatchStatus::Settled !== $match->getStatus()) {
            $this->records($match);
        }
    }

    private function firstMatch(): TeamMatch
    {
        return $this->roundRobin()[0];
    }

    /**
     * Les trois matchs du round robin, dans leur ordre de passage.
     *
     * @return list<TeamMatch>
     */
    private function roundRobin(): array
    {
        $matches = self::getContainer()->get(TeamMatchRepository::class)->ofEvent($this->event());
        self::assertCount(3, $matches);

        return $matches;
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

    /** Poser une vue sur la partie, comme le desk le fait. */
    private function project(MasterView $view): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $this->event()->project($view);
        $entityManager->flush();
        $entityManager->clear();
    }

    /** Le mur, réglé sur le match du dimanche. */
    private function projects(): Crawler
    {
        $this->project(MasterView::TeamMatch);

        $crawler = $this->client->request('GET', '/e/'.$this->code.'/master?t='.self::TOKEN);
        self::assertResponseIsSuccessful();

        return $crawler;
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

    private function joins(string $nickname): void
    {
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'nickname' => $nickname,
            'avatar' => Avatars::next(),
            'role' => 'player',
        ]);
        $this->client->followRedirect();
        $this->client->getCookieJar()->clear();
    }
}
