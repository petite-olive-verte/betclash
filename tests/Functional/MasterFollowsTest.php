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
use App\Module\Core\Service\ProjectScreen;
use App\Module\Duels\Domain\DuelStatus;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Service\GenerateRound;
use App\Module\Duels\Service\PublishRound;
use App\Module\Duels\Service\RecordLeg;
use App\Module\Teams\Domain\TeamMatchStatus;
use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Repository\TeamMatchRepository;
use App\Module\Teams\Repository\TeamRepository;
use App\Module\Teams\Service\ComposeTeams;
use App\Module\Teams\Service\RecordTeamMatchLeg;
use App\Shared\Realtime\Topic;
use App\Tests\Support\Avatars;
use App\Tests\Support\PublishesTeamRounds;
use App\Tests\Support\SpyHub;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Le mur suit la partie tout seul (MVP-18b, #97).
 *
 * À la partie de test du 26 septembre 2026, un duel se jouait et le
 * vidéoprojecteur montrait encore le lobby : personne n'avait pensé à choisir
 * la vue au desk. Quatre moments du programme la choisissent désormais à sa
 * place, et le commissaire garde la main entre deux.
 *
 * On observe là où la salle regarde : la vue que la partie porte, et ce qui
 * part vers le mur sur le canal `state`. Jamais l'écouteur, jamais sa
 * priorité — ce sont des détails internes, et les déplacer ne doit pas casser
 * un test.
 */
final class MasterFollowsTest extends WebTestCase
{
    use PublishesTeamRounds;

    use StartsTheGame;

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
    }

    #[TestDox('Publier un tour met la grille au mur, et la pousse')]
    public function testPublishingARoundPutsTheGridOnTheWallAndPushesIt(): void
    {
        $this->publishesARound();

        self::assertSame(MasterView::Round, $this->event()->getMasterView());
        self::assertStringContainsString('Tour 1', $this->lastOnTheWall());
    }

    #[TestDox('La première manche met le duel au mur, guichet déjà fermé')]
    public function testTheFirstLegPutsTheDuelOnTheWallWithItsWindowAlreadyClosed(): void
    {
        $duel = $this->playedDuelOf($this->publishesARound());

        $this->records($duel);

        self::assertSame(MasterView::Duel, $this->event()->getMasterView());

        $wall = $this->lastOnTheWall();
        self::assertStringContainsString('master-duel-'.$duel->getId()->toRfc4122(), $wall);
        // Le coup d'envoi ferme le guichet : la salle ne doit pas lire des
        // cotes vivantes sous un duel qui a commencé.
        self::assertStringContainsString('Paris fermés', $wall);
    }

    #[TestDox('Le choix du commissaire tient : la manche suivante ne reprend pas le mur')]
    public function testTheCommissionerChoiceHoldsTheNextLegDoesNotTakeTheWallBack(): void
    {
        $duel = $this->playedDuelOf($this->publishesARound());
        $this->records($duel);

        // Trente secondes de classement au milieu d'un duel : c'est le geste
        // du commissaire, et rien ne doit le lui arracher avant le moment
        // suivant.
        $this->projects(MasterView::Ranking);
        $this->records($duel);

        self::assertSame(MasterView::Ranking, $this->event()->getMasterView());
    }

    #[TestDox('Le commissaire reprend le mur au verdict tenu, vue comme épingle')]
    public function testTheCommissionerTakesTheWallBackFromTheHeldVerdict(): void
    {
        $round = $this->publishesARound();
        [$first, $other] = $this->playedDuelsOf($round);

        $this->settles($first);

        // Une vue posée après le verdict tient : un choix postérieur au fait
        // reprend le mur, comme un fait postérieur au choix le reprend.
        $this->projects(MasterView::Ranking);
        self::assertSame(MasterView::Ranking, $this->event()->getMasterView());

        // Et l'épingle, de même : c'est le dernier écrivain qui gagne.
        $this->follows($other);

        self::assertTrue($this->event()->isFocusedOnDuel($other->getId()));
        self::assertStringContainsString('master-duel-'.$other->getId()->toRfc4122(), $this->lastOnTheWall());
    }

    #[TestDox("Le coup d'envoi suivant relâche le verdict que le greffier n'a pas rendu")]
    public function testTheNextKickOffReleasesTheVerdictTheClerkDidNotGiveBack(): void
    {
        $round = $this->publishesARound();
        [$first, $next] = $this->playedDuelsOf($round);

        // Personne n'épingle : c'est la confirmation du score qui accroche le
        // mur, et le greffier n'a pas appuyé sur « Duel suivant ».
        $this->settles($first);
        self::assertTrue($this->event()->isFocusedOnDuel($first->getId()));

        $this->records($next);

        self::assertNull($this->event()->getMasterFocusDuelId());
        self::assertStringContainsString('master-duel-'.$next->getId()->toRfc4122(), $this->lastOnTheWall());
    }

    #[TestDox("Le coup d'envoi suivant défait une épingle devenue caduque")]
    public function testTheNextKickOffUndoesAPinThatHasGoneStale(): void
    {
        $round = $this->publishesARound();
        [$first, $next] = $this->playedDuelsOf($round);

        // Le verdict est déjà tenu ; le commissaire épingle ce duel-là par
        // dessus, depuis la section L'écran. C'est un choix manuel, et il ne
        // survit pas plus que le verdict au coup d'envoi suivant.
        $this->settles($first);
        $this->follows($first);
        self::assertStringContainsString('master-duel-'.$first->getId()->toRfc4122(), $this->lastOnTheWall());

        $this->records($next);

        self::assertNull($this->event()->getMasterFocusDuelId());
        self::assertStringContainsString('master-duel-'.$next->getId()->toRfc4122(), $this->lastOnTheWall());
    }

    #[TestDox('Un verdict confirmé tient le mur, au lieu de laisser la place au duel suivant')]
    public function testAConfirmedVerdictHoldsTheWallInsteadOfYieldingToTheNextDuel(): void
    {
        $round = $this->publishesARound();
        [$first, $next] = $this->playedDuelsOf($round);

        // Le mur est reposé sur la grille juste avant la manche décisive : le
        // verdict doit le reprendre d'où qu'il vienne, et non seulement d'une
        // vue « duel » qu'il occupait déjà.
        $this->records($first);
        $this->projects(MasterView::Round);
        $this->settles($first);

        self::assertSame(MasterView::Duel, $this->event()->getMasterView());
        self::assertTrue($this->event()->isFocusedOnDuel($first->getId()));

        $wall = $this->lastOnTheWall();
        self::assertStringContainsString('master-duel-'.$first->getId()->toRfc4122(), $wall);
        self::assertStringNotContainsString('master-duel-'.$next->getId()->toRfc4122(), $wall);
    }

    #[TestDox('Rien de ce qui part pendant le verdict ne montre le duel suivant')]
    public function testNothingPushedDuringTheVerdictShowsTheNextDuel(): void
    {
        $round = $this->publishesARound();
        [$first, $next] = $this->playedDuelsOf($round);

        $this->records($first);
        SpyHub::forget();

        $this->settles($first);

        // Le mur s'accroche au verdict avant que quoi que ce soit d'autre ne
        // republie : sans ça, la salle verrait passer le duel suivant une
        // fraction de seconde — le défaut qu'on corrige, en plus court.
        $published = SpyHub::on(Topic::state($this->event()->getId()));
        self::assertNotSame([], $published, 'Le verdict n\'a rien poussé vers le mur.');

        foreach ($published as $update) {
            self::assertStringNotContainsString(
                'master-duel-'.$next->getId()->toRfc4122(),
                $update->getData(),
            );
        }
    }

    #[TestDox('Poser les équipes met les équipes au mur')]
    public function testFormingTheTeamsPutsThemOnTheWall(): void
    {
        $this->forms();

        self::assertSame(MasterView::Draft, $this->event()->getMasterView());
        self::assertStringContainsString('Équipe Alice', $this->lastOnTheWall());
    }

    #[TestDox("La première manche d'un match d'équipe met le match au mur")]
    public function testTheFirstLegOfATeamMatchPutsTheMatchOnTheWall(): void
    {
        $this->reachesTheTeamMatchesPhase();
        $this->projects(MasterView::Ranking);

        $match = $this->firstMatch();
        $this->recordsTeamLeg($match);

        self::assertSame(MasterView::TeamMatch, $this->event()->getMasterView());
        self::assertStringContainsString($match->getTeamA()->getName(), $this->lastOnTheWall());
    }

    #[TestDox("Le verdict d'un match tient le mur, et le coup d'envoi suivant le rend à la file")]
    public function testATeamMatchVerdictHoldsTheWallAndTheNextKickOffGivesItBack(): void
    {
        $this->reachesTheTeamMatchesPhase();
        [$first, $next] = $this->firstMatches();

        $this->settlesTeamMatch($first);

        self::assertSame(MasterView::TeamMatch, $this->event()->getMasterView());
        self::assertTrue($this->event()->isFocusedOnMatch($first->getId()));
        self::assertStringContainsString('master-match-'.$first->getId()->toRfc4122(), $this->lastOnTheWall());

        // Le greffier n'a pas appuyé sur « Match suivant » et la table
        // suivante démarre : le mur ne peut pas rester sur un verdict pendant
        // qu'on joue.
        $this->recordsTeamLeg($next);

        self::assertNull($this->event()->getMasterFocusMatchId());
        self::assertStringContainsString('master-match-'.$next->getId()->toRfc4122(), $this->lastOnTheWall());
    }

    #[TestDox("Corriger une liste d'équipe ne reprend pas le mur au match en cours")]
    public function testFixingATeamRosterDoesNotTakeTheWallFromTheRunningMatch(): void
    {
        $this->reachesTheTeamMatchesPhase();
        $this->recordsTeamLeg($this->firstMatch());

        // 15 h, quelqu'un n'est pas là et le commissaire corrige une liste.
        // La salle, elle, regarde un match.
        $this->assigns('Théo', 'Équipe Alice');

        self::assertSame(MasterView::TeamMatch, $this->event()->getMasterView());
    }

    #[TestDox('Un moment qui ne change pas la vue ne republie rien de plus')]
    public function testAMomentThatDoesNotChangeTheViewPublishesNothingMore(): void
    {
        $this->publishesARound();
        SpyHub::forget();

        // La grille est déjà au mur : le tour 2 la rafraîchit, une fois, et
        // n'a rien à décider de plus.
        $this->publishesARound();

        $event = $this->event();
        self::assertSame(MasterView::Round, $event->getMasterView());
        self::assertCount(1, SpyHub::on(Topic::state($event->getId())));
    }

    /** Ce que le mur a reçu en dernier sur son canal. */
    private function lastOnTheWall(): string
    {
        $published = SpyHub::on(Topic::state($this->event()->getId()));
        self::assertNotSame([], $published, 'Rien n\'est parti vers le mur.');

        return \end($published)->getData();
    }

    private function event(): Event
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        $event = self::getContainer()->get(EventRepository::class)->findOneBy(['joinCode' => $this->code]);
        self::assertInstanceOf(Event::class, $event);

        return $event;
    }

    private function publishesARound(): Round
    {
        $event = $this->event();

        // La salle est au complet : le commissaire lance la partie, sans quoi
        // il n'y a ni tour ni marché (MVP-19b, #96).
        self::startTheGame($event);

        return self::getContainer()->get(PublishRound::class)(
            $event,
            self::getContainer()->get(GenerateRound::class)($event),
        );
    }

    /** Poser une vue sur la partie, comme le desk le fait. */
    private function projects(MasterView $view): void
    {
        self::getContainer()->get(ProjectScreen::class)($this->event(), $view);
    }

    /**
     * Les équipes, menées par les premiers entrés.
     *
     * Trois, et non quatre : six joueurs ne remplissent pas plus d'équipes à
     * deux joueurs chacune (#137).
     */
    private function forms(): void
    {
        $event = $this->event();
        $captains = \array_map(
            fn (string $nickname): Participant => $this->participant($nickname, $event),
            ['Alice', 'Malo', 'Zoé'],
        );

        self::getContainer()->get(ComposeTeams::class)->create($event, $captains);
    }

    /**
     * Le programme jusqu'au dimanche matin : c'est l'activation de la phase
     * qui pose le round robin et ouvre ses marchés.
     */
    private function reachesTheTeamMatchesPhase(): void
    {
        $this->forms();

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

    private function firstMatch(): TeamMatch
    {
        $matches = self::getContainer()->get(TeamMatchRepository::class)->ofEvent($this->event());
        self::assertNotSame([], $matches, 'Le round robin n\'a pas de match.');

        return $matches[0];
    }

    /** Une manche pour le premier camp, comme le greffier la saisit. */
    private function recordsTeamLeg(TeamMatch $match): void
    {
        $fresh = self::getContainer()->get(EntityManagerInterface::class)->find(TeamMatch::class, $match->getId());
        self::assertInstanceOf(TeamMatch::class, $fresh);

        self::getContainer()->get(RecordTeamMatchLeg::class)($fresh, $fresh->getTeamA());
    }

    /**
     * Les deux premiers matchs de la phase, dans leur ordre de passage.
     *
     * @return array{TeamMatch, TeamMatch}
     */
    private function firstMatches(): array
    {
        $matches = self::getContainer()->get(TeamMatchRepository::class)->ofEvent($this->event());
        self::assertGreaterThan(1, \count($matches), 'Il faut deux matchs pour observer le passage de l\'un à l\'autre.');

        return [$matches[0], $matches[1]];
    }

    /** Le match joué jusqu'au verdict, gagné par son premier camp. */
    private function settlesTeamMatch(TeamMatch $match): void
    {
        while (TeamMatchStatus::Settled !== $this->reloadMatch($match)->getStatus()) {
            $this->recordsTeamLeg($match);
        }
    }

    private function reloadMatch(TeamMatch $match): TeamMatch
    {
        $fresh = self::getContainer()->get(EntityManagerInterface::class)->find(TeamMatch::class, $match->getId());
        self::assertInstanceOf(TeamMatch::class, $fresh);

        return $fresh;
    }

    /** Déplacer un joueur d'une équipe à l'autre, comme le desk le fait. */
    private function assigns(string $nickname, string $team): void
    {
        $event = $this->event();

        foreach (self::getContainer()->get(TeamRepository::class)->ofEvent($event) as $found) {
            if ($found->getName() === $team) {
                self::getContainer()->get(ComposeTeams::class)
                    ->assign($event, $this->participant($nickname, $event), $found);

                return;
            }
        }

        self::fail(\sprintf('L\'équipe « %s » n\'existe pas.', $team));
    }

    /** Épingler un duel, comme le desk le fait depuis l'onglet « Écran ». */
    private function follows(Duel $duel): void
    {
        self::getContainer()->get(ProjectScreen::class)->follow($this->event(), $duel->getId());
    }

    /** Le duel joué jusqu'au verdict, gagné par son premier camp. */
    private function settles(Duel $duel): void
    {
        while (DuelStatus::Settled !== $this->reload($duel)->getStatus()) {
            $this->records($duel);
        }
    }

    /** Une manche pour le premier camp, comme le greffier la saisit. */
    private function records(Duel $duel): void
    {
        $fresh = $this->reload($duel);

        self::getContainer()->get(RecordLeg::class)($fresh, $fresh->getParticipantA());
    }

    /** Le même duel, rattaché : les aides de ce fichier vident l'unité de travail. */
    private function reload(Duel $duel): Duel
    {
        $fresh = self::getContainer()->get(EntityManagerInterface::class)->find(Duel::class, $duel->getId());
        self::assertInstanceOf(Duel::class, $fresh);

        return $fresh;
    }

    private function playedDuelOf(Round $round): Duel
    {
        return $this->playedDuelsOf($round)[0];
    }

    /**
     * Les duels du tour qui se jouent vraiment, dans leur ordre de passage.
     *
     * @return list<Duel>
     */
    private function playedDuelsOf(Round $round): array
    {
        $duels = [];

        foreach ($round->getDuels() as $duel) {
            if (!$duel->isJoker()) {
                $duels[] = $duel;
            }
        }

        self::assertGreaterThan(1, \count($duels), 'Le tour n\'a pas deux duels joués.');

        return $duels;
    }

    /** Le participant, rattaché à la même unité de travail que `$event`. */
    private function participant(string $nickname, Event $event): Participant
    {
        $participant = self::getContainer()->get(ParticipantRepository::class)
            ->findOneBy(['event' => $event, 'nickname' => $nickname]);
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
