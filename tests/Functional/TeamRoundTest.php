<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\MarketStatus;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\LedgerEntryRepository;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Duels\Service\GenerateRound;
use App\Module\Duels\Service\PublishRound;
use App\Module\Games\Contract\CatalogueEntry;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Module\Games\Contract\ScoringMode;
use App\Module\Games\Entity\Game;
use App\Module\Games\Repository\GameRepository;
use App\Module\Teams\Domain\Exception\InvalidTeamMatch;
use App\Module\Teams\Domain\Exception\InvalidTeamRound;
use App\Module\Teams\Domain\TeamMatchStatus;
use App\Module\Teams\Domain\TeamPairing;
use App\Module\Teams\Domain\TeamRoundPairing;
use App\Module\Teams\Domain\TeamRoundPreview;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Entity\TeamMember;
use App\Module\Teams\Entity\TeamRound;
use App\Module\Teams\Event\TeamMatchAnnounced;
use App\Module\Teams\Event\TeamMatchBetsOpened;
use App\Module\Teams\Repository\TeamMatchRepository;
use App\Module\Teams\Repository\TeamRepository;
use App\Module\Teams\Repository\TeamRoundRepository;
use App\Module\Teams\Service\CancelTeamMatch;
use App\Module\Teams\Service\GenerateTeamRound;
use App\Module\Teams\Service\OpenTeamMatchBets;
use App\Module\Teams\Service\PublishTeamRound;
use App\Module\Teams\Service\UnplayedTeamGames;
use App\Tests\Support\SpyBus;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Générer un tour d'équipes, le publier, et ce que la publication déclenche
 * (#148, doc/03-flow-partie.md §6).
 *
 * Le dimanche se tient comme le samedi : le desk choisit un jeu d'équipe,
 * chaque équipe y joue une fois, et l'adversaire tourne d'un jeu au suivant.
 *
 * La rotation a ses tests unitaires (`RoundRobinTest`). Ici on regarde ce que
 * la base et le bus en font : les matchs posés, les marchés ouverts derrière,
 * et les refus qui protègent le commissaire.
 */
final class TeamRoundTest extends KernelTestCase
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

    #[TestDox('Un tour d\'équipes se génère sans rien écrire en base')]
    public function testATeamRoundIsGeneratedWithoutWritingAnything(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob', 'Chloé', 'David');

        $preview = $this->generate();

        self::assertSame(1, $preview->number);
        self::assertSame($this->teamGames()[0], $preview->game->name);
        self::assertNull($preview->pairing->resting);

        // Le premier tour du cercle sur les équipes dans l'ordre de leur rang :
        // la première contre la dernière, puis les deux du milieu.
        self::assertSame(
            ['Équipe Alice — Équipe David', 'Équipe Bob — Équipe Chloé'],
            \array_map(
                static fn (TeamPairing $match): string => $preview->nameOf($match->a).' — '.$preview->nameOf($match->b),
                $preview->pairing->matches,
            ),
        );

        // Rien n'est publié tant que le commissaire n'a pas tranché.
        self::assertSame([], self::getContainer()->get(TeamRoundRepository::class)->of($this->event));
        self::assertCount(0, $this->teamMatches());
        self::assertCount(0, SpyBus::of(TeamMatchAnnounced::class));
    }

    #[TestDox('Publier le tour pose ses matchs, au jeu du tour et dans leur ordre de passage')]
    public function testPublishingTheRoundWritesItsMatchesOnTheGameOfTheRoundInPlayingOrder(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob', 'Chloé', 'David');

        $preview = $this->generate();
        $round = $this->publish($preview);

        self::assertSame(1, $round->getNumber());
        self::assertSame($preview->game->id->toRfc4122(), $round->getGameId()->toRfc4122());
        self::assertSame(PhaseKind::TeamMatches, $round->getPhase()->getKind());

        $matches = $this->teamMatches();

        self::assertSame(
            ['1 · Équipe Alice — Équipe David', '2 · Équipe Bob — Équipe Chloé'],
            \array_map(
                static fn (TeamMatch $match): string => \sprintf('%d · %s — %s', $match->getNumber(), $match->getTeamA()->getName(), $match->getTeamB()->getName()),
                $matches,
            ),
        );

        foreach ($matches as $match) {
            self::assertSame($round->getId()->toRfc4122(), $match->getRound()?->getId()->toRfc4122());
            self::assertSame($round->getGameId()->toRfc4122(), $match->getGameId()->toRfc4122());
            self::assertSame(TeamMatchStatus::Announced, $match->getStatus());
            self::assertSame([], $match->getRelaxations());
        }
    }

    #[TestDox('Un tour sur un jeu sans paris fige ce réglage sur ses matchs : leurs paris ne s\'ouvrent jamais')]
    public function testARoundOnAGameWithoutBetsGivesMatchesThatNeverOpenBets(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob', 'Chloé', 'David');

        $preview = $this->generate();
        $game = self::getContainer()->get(GameRepository::class)->find($preview->game->id);
        self::assertInstanceOf(Game::class, $game);
        $game->configure(ScoringMode::Legs, false);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $this->publish($preview);

        self::assertCount(2, $this->teamMatches());

        // Le réglage du catalogue bouge après la publication : le match garde
        // celui de sa publication.
        $game->configure(ScoringMode::Legs, true);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        [$match] = $this->teamMatches();
        self::assertFalse($match->opensBets());

        try {
            self::getContainer()->get(OpenTeamMatchBets::class)($match);
            self::fail('Les paris d\'un match sans paris se sont ouverts.');
        } catch (InvalidTeamMatch $refusal) {
            self::assertSame('Ce jeu se joue sans paris : lance le match directement.', $refusal->getMessage());
        }

        self::assertCount(0, SpyBus::of(TeamMatchBetsOpened::class));
    }

    #[TestDox('Un tour publié annonce ses matchs sans ouvrir aucun marché : les paris attendent leur moment')]
    public function testAPublishedRoundOpensNoMarketYet(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob', 'Chloé', 'David');

        $this->publish($this->generate());

        self::assertCount(2, SpyBus::of(TeamMatchAnnounced::class));

        foreach ($this->teamMatches() as $match) {
            self::assertNull(self::getContainer()->get(MarketRepository::class)->findOneBySubject(SubjectType::TeamMatch, $match->getId(), MarketKind::Winner));
        }

        self::assertCount(0, self::getContainer()->get(LedgerEntryRepository::class)->findBy(['kind' => LedgerKind::HouseSeed]));
    }

    #[TestDox('Le moment des paris d\'un match ouvre son marché, et le sien seul, avec l\'amorce de la maison sur les deux équipes')]
    public function testOpeningTheBetsOfAMatchOpensItsMarketOnly(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob', 'Chloé', 'David');
        $this->publish($this->generate());
        [$first, $second] = $this->teamMatches();

        self::getContainer()->get(OpenTeamMatchBets::class)($first);

        $market = self::getContainer()->get(MarketRepository::class)->findOneBySubject(SubjectType::TeamMatch, $first->getId(), MarketKind::Winner);
        self::assertInstanceOf(Market::class, $market);
        self::assertSame(MarketStatus::Open, $market->getStatus());

        $labels = [];

        foreach ($market->getOutcomes() as $camp) {
            // Un camp d'équipe se désigne par son équipe, jamais par un
            // joueur (doc/02-base-de-donnees.md §6).
            self::assertNotNull($camp->getRefTeamId());
            $labels[] = $camp->getLabel();
        }

        // Les deux camps sont les deux équipes de ce match, et elles seules.
        $playing = [$first->getTeamA()->getName(), $first->getTeamB()->getName()];
        \sort($labels);
        \sort($playing);
        self::assertSame($playing, $labels);
        self::assertSame($labels, \array_values(\array_intersect($labels, ['Équipe Alice', 'Équipe Bob', 'Équipe Chloé', 'Équipe David'])));
        self::assertNull(self::getContainer()->get(MarketRepository::class)->findOneBySubject(SubjectType::TeamMatch, $second->getId(), MarketKind::Winner));
        // Un match, deux camps : deux amorces.
        self::assertCount(2, self::getContainer()->get(LedgerEntryRepository::class)->findBy(['kind' => LedgerKind::HouseSeed]));
    }

    #[TestDox('Chaque jeu donne un tour, et l\'adversaire tourne d\'un jeu au suivant')]
    public function testEachGameGivesOneRoundAndTheOpponentTurnsFromGameToGame(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob', 'Chloé', 'David');

        // Quatre équipes, trois jeux : le cercle compte trois tours, et chaque
        // paire d'équipes se rencontre une fois.
        $games = [];

        foreach ([1, 2, 3] as $number) {
            $game = $this->unplayed()[0];
            $games[] = $game->id->toRfc4122();

            $round = $this->publish($this->generate($game->id->toRfc4122()));

            self::assertSame($number, $round->getNumber());
            self::assertSame($game->id->toRfc4122(), $round->getGameId()->toRfc4122());
        }

        // Trois jeux distincts : un tour publié consomme le sien.
        self::assertSame($games, \array_values(\array_unique($games)));

        $matches = $this->teamMatches();
        $pairs = [];

        foreach ($matches as $match) {
            $pair = [(string) $match->getTeamA()->getCaptain()?->getNickname(), (string) $match->getTeamB()->getCaptain()?->getNickname()];
            \sort($pair);
            $pairs[] = \implode('|', $pair);
        }

        \sort($pairs);

        self::assertSame(['Alice|Bob', 'Alice|Chloé', 'Alice|David', 'Bob|Chloé', 'Bob|David', 'Chloé|David'], $pairs);
        // L'ordre de passage continue d'un tour au suivant.
        self::assertSame([1, 2, 3, 4, 5, 6], \array_map(static fn (TeamMatch $match): int => $match->getNumber(), $matches));
    }

    #[TestDox('Le jeu joué en 1v1 le samedi n\'est pas au dimanche ; son jumeau d\'équipe, si, et reste à jouer')]
    public function testTheGamePlayedOneVersusOneOnSaturdayIsNotOnSundayButItsTeamTwinIs(): void
    {
        $this->player('Figurante');
        $this->player('Figurant');
        self::getContainer()->get(ChangePhase::class)->start($this->event);

        $saturday = self::getContainer()->get(PublishRound::class)(
            $this->event,
            self::getContainer()->get(GenerateRound::class)($this->event),
        );
        $played = \array_values(\array_filter(
            self::getContainer()->get(CatalogueReaderInterface::class)->forDuels($this->event),
            static fn (CatalogueEntry $game): bool => $game->id->equals($saturday->getGameId()),
        ))[0];

        $this->reachesSunday();
        $this->composes('Alice', 'Bob');

        // Un jeu n'a qu'un format (#149) : le dimanche joue son jumeau.
        $twin = \array_values(\array_filter(
            $this->unplayed(),
            static fn (CatalogueEntry $game): bool => $game->name === $played->name.' en équipe',
        ));
        self::assertCount(1, $twin, \sprintf('« %s en équipe » n\'est pas à jouer le dimanche.', $played->name));
        self::assertSame($twin[0]->id->toRfc4122(), $this->publish($this->generate($twin[0]->id->toRfc4122()))->getGameId()->toRfc4122());

        $this->expectException(InvalidTeamRound::class);
        $this->expectExceptionMessage('Ce jeu n\'est pas au catalogue des jeux d\'équipe');

        $this->generate($saturday->getGameId()->toRfc4122());
    }

    #[TestDox('Un jeu déjà joué en équipe est refusé, et le desk ne le propose plus')]
    public function testAGameAlreadyPlayedInTeamIsRefusedAndNoLongerOffered(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob', 'Chloé', 'David');

        $played = $this->publish($this->generate())->getGameId()->toRfc4122();

        self::assertNotContains($played, \array_map(
            static fn (CatalogueEntry $game): string => $game->id->toRfc4122(),
            $this->unplayed(),
        ));

        $this->expectException(InvalidTeamRound::class);
        $this->expectExceptionMessage('Ce jeu a déjà été joué en équipe : choisis-en un autre dans la liste.');

        $this->generate($played);
    }

    #[TestDox('Sans jeu nommé, le tour prend le premier de ceux qui restent')]
    public function testWithoutANamedGameTheRoundTakesTheFirstOfThoseLeft(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob', 'Chloé', 'David');

        $first = $this->publish($this->generate())->getGameId()->toRfc4122();
        $second = $this->generate()->game->id->toRfc4122();

        self::assertNotSame($first, $second);
        self::assertSame($this->unplayed()[0]->id->toRfc4122(), $second);
    }

    #[TestDox('Le catalogue plus long que la rotation : la revanche est permise, déclarée, et gardée en base')]
    public function testWhenTheCatalogueOutlastsTheRotationTheRematchIsDeclaredAndKept(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob', 'Chloé', 'David');

        foreach ([1, 2, 3] as $ignored) {
            $preview = $this->generate();
            self::assertSame([], $preview->pairing->warnings);
            $this->publish($preview);
        }

        // Le cercle de quatre équipes compte trois tours, et le catalogue six
        // jeux d'équipe : le quatrième rejoue les paires du premier.
        $fourth = $this->generate();

        self::assertSame(['2 matchs entre équipes qui se sont déjà rencontrées'], $fourth->pairing->warnings);

        foreach ($this->publish($fourth)->getMatches() as $match) {
            self::assertSame(['rematch'], $match->getRelaxations());
        }
    }

    #[TestDox('Un match annulé n\'est pas une rencontre : la paire revient sans revanche')]
    public function testACancelledMatchIsNotAnEncounter(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob');

        $first = $this->publish($this->generate())->getMatches()[0];
        self::getContainer()->get(CancelTeamMatch::class)($first, 'Blessure : le match ne se joue pas.');

        // Deux équipes : le cercle n'a qu'un tour, donc le deuxième jeu les
        // oppose à nouveau. Le premier match n'ayant pas eu lieu, rien n'est
        // relâché.
        self::assertSame([], $this->generate()->pairing->warnings);
    }

    #[TestDox('Un match du round robin d\'avant compte comme une rencontre')]
    public function testAMatchOfTheFormerRoundRobinCountsAsAnEncounter(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob');

        // Une partie commencée avant #148 : l'activation avait posé le match
        // d'un bloc, sans tour.
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $phase = $this->event->getActivePhase();
        self::assertNotNull($phase);
        $teams = self::getContainer()->get(TeamRepository::class)->ofEvent($this->event);
        $entityManager->persist(new TeamMatch($phase, 1, $teams[0], $teams[1], $this->unplayed()[0]->id, 2));
        $entityManager->flush();

        $preview = $this->generate();

        self::assertSame(['1 match entre équipes qui se sont déjà rencontrées'], $preview->pairing->warnings);
        // Et le match suivant passe après lui.
        self::assertSame(2, $this->publish($preview)->getMatches()[0]->getNumber());
    }

    #[TestDox('Sans jeu d\'équipe au catalogue, le tour est refusé, et le refus dit où en ajouter')]
    public function testWithoutATeamGameInTheCatalogueTheRoundIsRefused(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob');

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->getConnection()->executeStatement("UPDATE game_game SET status = 'retired' WHERE format = 'team'");
        $entityManager->clear();
        $this->event = self::getContainer()->get(EventRepository::class)->findOneByJoinCode($this->event->getJoinCode()) ?? $this->event;

        $this->expectException(InvalidTeamRound::class);
        $this->expectExceptionMessage('Aucun jeu d\'équipe n\'est retenu au catalogue : ajoute-en depuis la section « Les jeux ».');

        $this->generate();
    }

    #[TestDox('À nombre impair d\'équipes, l\'aperçu nomme celle qui se repose, et elle n\'a pas de match')]
    public function testWithAnOddNumberOfTeamsThePreviewNamesTheOneThatRests(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob', 'Chloé');

        $preview = $this->generate();

        self::assertNotNull($preview->pairing->resting);
        self::assertSame('Équipe Alice', $preview->nameOf($preview->pairing->resting));

        $matches = $this->publish($preview)->getMatches();

        self::assertCount(1, $matches);
        self::assertSame('Équipe Bob', $matches[0]->getTeamA()->getName());
        self::assertSame('Équipe Chloé', $matches[0]->getTeamB()->getName());

        // Le repos tourne : au jeu suivant, c'est une autre équipe.
        self::assertSame('Équipe Bob', $this->generate()->nameOf((string) $this->generate()->pairing->resting));
    }

    #[TestDox('Activer la phase du dimanche ne pose aucun match')]
    public function testActivatingTheSundayPhaseLaysDownNoMatch(): void
    {
        // Les équipes sont posées le samedi soir. Le dimanche matin, la phase
        // s'ouvre, et rien ne se génère : les marchés ne s'ouvrent que sur ce
        // que le commissaire publie.
        $this->composes('Alice', 'Bob', 'Chloé', 'David');
        $this->opensSunday();

        self::assertSame(PhaseKind::TeamMatches, $this->event->getActivePhase()?->getKind());
        self::assertCount(0, $this->teamMatches());
        self::assertCount(0, SpyBus::of(TeamMatchAnnounced::class));

        // Le premier tour est bien le premier : rien n'a bougé le cercle.
        self::assertSame(1, $this->generate()->number);
    }

    #[TestDox('Avant le lancement, aucun tour d\'équipes ne se génère')]
    public function testBeforeTheLaunchNoTeamRoundIsGenerated(): void
    {
        $this->composes('Alice', 'Bob');

        $this->expectException(InvalidTeamRound::class);
        $this->expectExceptionMessage('La partie n\'est pas lancée : lance-la depuis la direction avant de générer un tour d\'équipes.');

        $this->generate();
    }

    #[TestDox('Tant que la phase du dimanche n\'est pas ouverte, aucun tour d\'équipes ne se génère')]
    public function testWhileTheSundayPhaseIsNotOpenNoTeamRoundIsGenerated(): void
    {
        // Les équipes se saisissent le samedi soir. Publier alors ouvrirait
        // les marchés pour la nuit.
        $this->player('Figurante');
        $this->player('Figurant');
        self::getContainer()->get(ChangePhase::class)->start($this->event);
        $this->composes('Alice', 'Bob');

        $this->expectException(InvalidTeamRound::class);
        $this->expectExceptionMessage('La phase « Équipes — draft et matchs » n\'est pas ouverte : ouvre-la depuis la direction avant de générer un tour d\'équipes.');

        $this->generate();
    }

    #[TestDox('Une phase du dimanche close ne reçoit plus de tour')]
    public function testAClosedSundayPhaseNoLongerReceivesARound(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob');
        self::getContainer()->get(ChangePhase::class)->next($this->event);

        $this->expectException(InvalidTeamRound::class);
        $this->expectExceptionMessage('La phase « Équipes — draft et matchs » est close : on n\'y publie plus de tour.');

        $this->generate();
    }

    #[TestDox('Moins de deux équipes : le tour est refusé, et le refus dit combien il y en a')]
    public function testFewerThanTwoTeamsTheRoundIsRefused(): void
    {
        $this->opensSunday();
        $this->composes('Alice');

        $this->expectException(InvalidTeamRound::class);
        $this->expectExceptionMessage('Il faut au moins deux équipes pour générer un tour, et il y en a 1. Forme-les dans la section « Les équipes ».');

        $this->generate();
    }

    #[TestDox('Tous les jeux d\'équipe joués : les matchs d\'équipe sont terminés')]
    public function testOnceEveryTeamGameIsPlayedSundayIsOver(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob');

        // Les fixtures comptent six jeux qui se jouent en équipe.
        foreach ([1, 2, 3, 4, 5, 6] as $ignored) {
            $this->publish($this->generate());
        }

        $this->expectException(InvalidTeamRound::class);
        $this->expectExceptionMessage('Tous les jeux d\'équipe du catalogue ont été joués : les matchs d\'équipe sont terminés.');

        $this->generate();
    }

    #[TestDox('Un jeu qui ne se joue qu\'en duel est refusé')]
    public function testAGameThatIsOnlyPlayedInDuelIsRefused(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob');

        $teamGames = \array_map(
            static fn (CatalogueEntry $game): string => $game->id->toRfc4122(),
            self::getContainer()->get(CatalogueReaderInterface::class)->forTeams($this->event),
        );

        foreach (self::getContainer()->get(CatalogueReaderInterface::class)->forDuels($this->event) as $game) {
            if (!\in_array($game->id->toRfc4122(), $teamGames, true)) {
                $this->expectException(InvalidTeamRound::class);
                $this->expectExceptionMessage('Ce jeu n\'est pas au catalogue des jeux d\'équipe : choisis-en un autre dans la liste.');

                $this->generate($game->id->toRfc4122());
            }
        }

        self::fail('Les fixtures ne comptent aucun jeu réservé au duel.');
    }

    #[TestDox('Un aperçu déjà publié ne se publie pas deux fois')]
    public function testAPreviewAlreadyPublishedIsNotPublishedTwice(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob');

        $preview = $this->generate();
        $this->publish($preview);

        try {
            $this->publish($preview);
            self::fail('Le même aperçu a été publié deux fois.');
        } catch (InvalidTeamRound $refusal) {
            self::assertSame('Le tour 1 est déjà publié. Régénère l\'aperçu.', $refusal->getMessage());
        }

        self::assertCount(1, $this->teamMatches());
    }

    #[TestDox('Un aperçu dont le jeu a été joué entre-temps est refusé à la publication')]
    public function testAPreviewWhoseGameWasPlayedInTheMeantimeIsRefused(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob');

        // Deux onglets : le second aperçu est composé sur le même jeu, mais
        // pour le tour 2, après que le premier a été publié.
        $first = $this->generate();
        $this->publish($first);
        $stale = new TeamRoundPreview(2, $first->game, $first->pairing, $first->names);

        $this->expectException(InvalidTeamRound::class);
        $this->expectExceptionMessage('Ce jeu a déjà été joué en équipe : choisis-en un autre dans la liste.');

        $this->publish($stale);
    }

    #[TestDox('Un aperçu qui nomme une équipe disparue est refusé à la publication')]
    public function testAPreviewNamingATeamThatIsGoneIsRefused(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob');

        $preview = $this->generate();
        $gone = new TeamRoundPreview(
            $preview->number,
            $preview->game,
            new TeamRoundPairing([new TeamPairing(1, $preview->pairing->matches[0]->a, '01900000-0000-7000-8000-000000000000')]),
        );

        try {
            $this->publish($gone);
            self::fail('Un match a été posé contre une équipe qui n\'existe pas.');
        } catch (InvalidTeamRound $refusal) {
            self::assertSame('Une équipe de l\'aperçu n\'existe plus. Régénère le tour.', $refusal->getMessage());
        }

        self::assertCount(0, $this->teamMatches());
    }

    #[TestDox('Tant que la phase du dimanche n\'est pas ouverte, aucun aperçu ne se publie')]
    public function testWhileTheSundayPhaseIsNotOpenNoPreviewIsPublished(): void
    {
        $this->opensSunday();
        $this->composes('Alice', 'Bob');
        $preview = $this->generate();

        // L'aperçu a vécu en session, et la phase s'est close entre-temps.
        self::getContainer()->get(ChangePhase::class)->next($this->event);

        $this->expectException(InvalidTeamRound::class);
        $this->expectExceptionMessage('La phase « Équipes — draft et matchs » est close : on n\'y publie plus de tour.');

        $this->publish($preview);
    }

    /** @return list<CatalogueEntry> */
    private function unplayed(): array
    {
        return self::getContainer()->get(UnplayedTeamGames::class)->of($this->event);
    }

    private function publish(TeamRoundPreview $preview): TeamRound
    {
        return self::getContainer()->get(PublishTeamRound::class)($this->event, $preview);
    }

    private function generate(?string $gameId = null): TeamRoundPreview
    {
        return self::getContainer()->get(GenerateTeamRound::class)($this->event, $gameId);
    }

    /** @return list<TeamMatch> */
    private function teamMatches(): array
    {
        return self::getContainer()->get(TeamMatchRepository::class)->ofEvent($this->event);
    }

    /**
     * Les jeux d'équipe du catalogue, par leur nom, dans son ordre.
     *
     * @return list<string>
     */
    private function teamGames(): array
    {
        return \array_map(
            static fn ($game): string => $game->name,
            self::getContainer()->get(CatalogueReaderInterface::class)->forTeams($this->event),
        );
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

    /** Le programme jusqu'au dimanche matin : duels, vote, draft, matchs. */
    private function opensSunday(): void
    {
        // Une partie ne se lance pas à vide : deux figurants suffisent.
        $this->player('Figurante');
        $this->player('Figurant');

        self::getContainer()->get(ChangePhase::class)->start($this->event);

        $this->reachesSunday();
    }

    private function reachesSunday(): void
    {
        $phases = self::getContainer()->get(ChangePhase::class);

        while (PhaseKind::TeamMatches !== $this->event->getActivePhase()?->getKind()) {
            $phases->next($this->event);
        }
    }

    private function player(string $nickname): Participant
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $participant = new Participant($this->event, Nickname::fromString($nickname), 'renard', ParticipantRole::Player);
        $entityManager->persist($participant);
        $entityManager->flush();

        return $participant;
    }
}
