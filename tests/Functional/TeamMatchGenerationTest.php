<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\MarketStatus;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Entity\Outcome;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\LedgerEntryRepository;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Service\ChangePhase;
use App\Module\Games\Contract\CatalogueEntry;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Entity\TeamMember;
use App\Module\Teams\Event\TeamMatchAnnounced;
use App\Module\Teams\Repository\TeamMatchRepository;
use App\Module\Teams\Service\GenerateTeamMatches;
use App\Tests\Support\SpyBus;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Le round robin du dimanche, généré à l'activation de la phase (MVP-21,
 * doc/03-flow-partie.md §6).
 *
 * Deux choses se jouent ici et elles ne se séparent pas : les matchs entrent
 * en base, et **leurs marchés s'ouvrent avec eux** — comme la publication d'un
 * tour ouvre d'un coup les marchés de tous ses duels.
 *
 * Le reste du fichier tourne autour d'une seule inquiétude : ce geste tombe
 * dans un handler de `EventPhaseChanged`, sur un bus `sync://`, après que
 * `ChangePhase::next()` a déjà écrit ses deux transitions. Tout ce qui lèverait
 * ici laisserait le commissaire devant un écran d'erreur sur une partie qui a
 * bougé, sans retour arrière.
 */
final class TeamMatchGenerationTest extends KernelTestCase
{
    private Event $event;

    protected function setUp(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        foreach (LedgerGuard::install() as $sql) {
            $entityManager->getConnection()->executeStatement($sql);
        }

        $this->event = self::getContainer()->get(OlympiadeFixtures::class)->load();

        SpyBus::forget();
    }

    #[TestDox('Quatre équipes donnent six matchs, numérotés dans leur ordre de passage')]
    public function testFourTeamsGiveSixMatchesNumberedInPlayingOrder(): void
    {
        $this->composes('Alice', 'Bob', 'Chloé', 'David');

        $this->reachesTheTeamMatchesPhase();

        $matches = $this->roundRobin();
        self::assertCount(6, $matches);
        self::assertSame([1, 2, 3, 4, 5, 6], \array_map(static fn (TeamMatch $match): int => $match->getNumber(), $matches));
    }

    #[TestDox('Chaque match porte un jeu du catalogue d\'équipe')]
    public function testEveryMatchCarriesATeamGameFromTheCatalogue(): void
    {
        $this->composes('Alice', 'Bob', 'Chloé', 'David');

        $this->reachesTheTeamMatchesPhase();

        $games = \array_map(
            static fn (CatalogueEntry $game): string => $game->id->toRfc4122(),
            self::getContainer()->get(CatalogueReaderInterface::class)->forTeams($this->event),
        );

        foreach ($this->roundRobin() as $match) {
            self::assertContains(
                $match->getGameId()->toRfc4122(),
                $games,
                \sprintf('Le match %d se joue sur un jeu qui n\'est pas au catalogue d\'équipe.', $match->getNumber()),
            );
        }
    }

    #[TestDox('Chaque match ouvre son marché, avec l\'amorce de la maison sur les deux équipes')]
    public function testEveryMatchOpensItsMarketWithTheHouseSeedOnBothTeams(): void
    {
        $this->composes('Alice', 'Bob', 'Chloé', 'David');

        $this->reachesTheTeamMatchesPhase();

        foreach ($this->roundRobin() as $match) {
            $market = $this->marketOf($match);

            self::assertInstanceOf(Market::class, $market, \sprintf('Le match %d n\'a pas de marché.', $match->getNumber()));
            self::assertSame(MarketStatus::Open, $market->getStatus());

            $camps = $market->getOutcomes();
            self::assertCount(2, $camps);

            foreach ($camps as $camp) {
                // Un camp d'équipe se désigne par son équipe, jamais par un
                // joueur : c'est `ref_team_id` qui porte le lien
                // (doc/02-base-de-donnees.md §6).
                self::assertNotNull($camp->getRefTeamId());
                self::assertNull($camp->getRefParticipantId());
            }
        }

        self::assertCount(12, $this->houseSeeds());
    }

    #[TestDox('Le camp d\'une équipe porte le nom de l\'équipe')]
    public function testATeamCampCarriesTheTeamName(): void
    {
        $this->composes('Alice', 'Bob', 'Chloé', 'David');

        $this->reachesTheTeamMatchesPhase();

        $market = $this->marketOf($this->roundRobin()[0]);
        self::assertInstanceOf(Market::class, $market);

        $labels = \array_map(static fn (Outcome $camp): string => $camp->getLabel(), $market->getOutcomes());
        \sort($labels);

        self::assertSame(['Équipe Alice', 'Équipe David'], $labels);
    }

    #[TestDox('Chaque match s\'annonce, une fois')]
    public function testEveryMatchIsAnnouncedOnce(): void
    {
        $this->composes('Alice', 'Bob', 'Chloé', 'David');

        $this->reachesTheTeamMatchesPhase();

        self::assertCount(6, SpyBus::of(TeamMatchAnnounced::class));
    }

    #[TestDox('Générer deux fois n\'ajoute pas un match de plus')]
    public function testGeneratingTwiceDoesNotAddASingleMatch(): void
    {
        $this->composes('Alice', 'Bob', 'Chloé', 'David');

        // L'activation génère ; le bouton de rattrapage du desk rappelle le
        // même service derrière elle.
        $this->reachesTheTeamMatchesPhase();
        $this->generates();

        self::assertCount(6, $this->roundRobin());
        // Ni une seconde amorce : `OpenMarket` rend le marché existant.
        self::assertCount(12, $this->houseSeeds());
    }

    #[TestDox('Activer la phase des matchs d\'équipe génère le round robin toute seule')]
    public function testActivatingTheTeamMatchesPhaseGeneratesTheRoundRobinOnItsOwn(): void
    {
        $this->composes('Alice', 'Bob', 'Chloé', 'David');

        $this->reachesTheTeamMatchesPhase();

        self::assertCount(6, $this->roundRobin());
        self::assertSame(
            $this->phaseOf(PhaseKind::TeamMatches)->getId()->toRfc4122(),
            $this->roundRobin()[0]->getPhase()->getId()->toRfc4122(),
        );
    }

    #[TestWith([0])]
    #[TestWith([1])]
    #[TestDox('Activer la phase sans assez d\'équipes ne génère rien, et ne casse rien')]
    public function testActivatingThePhaseWithoutEnoughTeamsGeneratesNothingAndBreaksNothing(int $teams): void
    {
        if (1 === $teams) {
            $this->composes('Alice');
        }

        // Le geste ne doit pas lever : `ChangePhase::next()` a déjà flushé ses
        // deux transitions quand ce handler tourne, et le commissaire se
        // retrouverait devant un 500 sur une partie qui a bougé.
        $this->reachesTheTeamMatchesPhase();

        self::assertSame([], $this->roundRobin());
        self::assertSame(PhaseKind::TeamMatches, $this->event->getActivePhase()?->getKind());
    }

    #[TestDox("Tant que la phase du dimanche n'est pas ouverte, rien ne se génère")]
    public function testNothingIsGeneratedWhileTheSundayPhaseIsNotOpenYet(): void
    {
        // Les équipes se saisissent le samedi soir. Si le bouton de rattrapage
        // acceptait une phase seulement au programme, les six marchés
        // s'ouvriraient dès la fin du draft et la salle parierait toute la
        // nuit sur des matchs du lendemain.
        $this->composes('Alice', 'Bob', 'Chloé', 'David');

        $this->generates();

        self::assertSame([], $this->roundRobin());
    }

    #[TestDox('Le commissaire en retard rattrape la génération après coup')]
    public function testALateCommissionerCatchesUpOnTheGenerationAfterwards(): void
    {
        // Il a lancé la phase avant d'avoir saisi les équipes : rien n'a été
        // généré, et il doit pouvoir le demander une fois les équipes posées.
        $this->reachesTheTeamMatchesPhase();
        self::assertSame([], $this->roundRobin());

        $this->composes('Alice', 'Bob', 'Chloé', 'David');
        $this->generates();

        self::assertCount(6, $this->roundRobin());
    }

    #[TestDox('Une phase des matchs d\'équipe fermée ne reçoit plus de round robin')]
    public function testAClosedTeamMatchesPhaseNoLongerReceivesARoundRobin(): void
    {
        $this->composes('Alice', 'Bob', 'Chloé', 'David');

        $this->reachesTheTeamMatchesPhase();
        $this->truncatesTheMatches();
        self::getContainer()->get(ChangePhase::class)->next($this->event);

        $this->generates();

        self::assertSame([], $this->roundRobin());
    }

    /** Le commissaire pose les équipes, capitaines seuls (MVP-20). */
    private function composes(string ...$captains): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $seed = 1;

        foreach ($captains as $nickname) {
            $captain = $this->player($nickname);
            $team = new Team($this->event, $captain, $seed);
            $entityManager->persist($team);
            $entityManager->persist(new TeamMember($team, $captain));
            ++$seed;
        }

        $entityManager->flush();
    }

    private function generates(): void
    {
        self::getContainer()->get(GenerateTeamMatches::class)($this->event);
    }

    /** Le programme jusqu'au dimanche matin : duels, vote, draft, matchs. */
    private function reachesTheTeamMatchesPhase(): void
    {
        // Une partie ne se lance pas à vide : deux figurants suffisent quand
        // le test n'a pas déjà posé d'équipes.
        $this->player('Figurante');
        $this->player('Figurant');

        $phases = self::getContainer()->get(ChangePhase::class);
        $phases->start($this->event);

        while (PhaseKind::TeamMatches !== $this->event->getActivePhase()?->getKind()) {
            $phases->next($this->event);
        }
    }

    /**
     * Vider les matchs sans passer par leur annulation : ce test-ci regarde la
     * garde de phase de la génération, pas ce que la clôture emporte.
     */
    private function truncatesTheMatches(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        foreach ($this->roundRobin() as $match) {
            $entityManager->remove($match);
        }

        $entityManager->flush();
    }

    /** @return list<TeamMatch> */
    private function roundRobin(): array
    {
        return self::getContainer()->get(TeamMatchRepository::class)->ofEvent($this->event);
    }

    private function marketOf(TeamMatch $match): ?Market
    {
        return self::getContainer()->get(MarketRepository::class)
            ->findOneBySubject(SubjectType::TeamMatch, $match->getId(), MarketKind::Winner);
    }

    /** @return list<LedgerEntry> */
    private function houseSeeds(): array
    {
        /** @var list<LedgerEntry> $seeds */
        $seeds = self::getContainer()->get(LedgerEntryRepository::class)->findBy(['kind' => LedgerKind::HouseSeed]);

        return $seeds;
    }

    private function phaseOf(PhaseKind $kind): Phase
    {
        foreach ($this->event->getPhases() as $phase) {
            if ($kind === $phase->getKind()) {
                return $phase;
            }
        }

        self::fail(\sprintf('Le programme ne compte aucune phase « %s ».', $kind->value));
    }

    /** Un joueur entré dans la partie, capitaine en puissance. */
    private function player(string $nickname): Participant
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $participant = new Participant($this->event, Nickname::fromString($nickname), 'renard', ParticipantRole::Player);
        $entityManager->persist($participant);
        $entityManager->flush();

        return $participant;
    }
}
