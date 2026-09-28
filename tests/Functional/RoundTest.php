<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\MarketStatus;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\Outcome;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\LedgerEntryRepository;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Domain\PhaseStatus;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Duels\Domain\DuelStatus;
use App\Module\Duels\Domain\Exception\InvalidRound;
use App\Module\Duels\Domain\RoundPreview;
use App\Module\Duels\Domain\RoundStatus;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Entity\Leg;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Event\DuelAnnounced;
use App\Module\Duels\Event\RoundPublished;
use App\Module\Duels\Repository\RoundRepository;
use App\Module\Duels\Service\CancelDuel;
use App\Module\Duels\Service\GenerateRound;
use App\Module\Duels\Service\PublishRound;
use App\Module\Duels\Service\UnplayedGames;
use App\Module\Games\Contract\CatalogueEntry;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Module\Games\Domain\GameFormat;
use App\Module\Games\Entity\Game;
use App\Module\Games\Repository\GameRepository;
use App\Tests\Support\ChoosesTheGameOfTheRound;
use App\Tests\Support\SpyBus;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Générer un tour, le publier, et ce que la publication déclenche
 * (MVP-13, MVP-13b, MVP-13c, doc/03-flow-partie.md §4).
 *
 * Un tour se joue à **un** jeu (#99), et un jeu donne autant de tours qu'il en
 * faut pour que chacun affronte tous les autres dessus (#123) : c'est cette
 * continuation, et ce qu'elle refuse tant qu'elle dure, qu'on regarde ici.
 *
 * Le round-robin lui-même a ses tests unitaires (`PlayerRoundRobinTest`) : ici
 * on regarde ce que la base et le bus en font — les duels posés, les jokers,
 * les marchés ouverts derrière, et les refus qui protègent le commissaire.
 */
final class RoundTest extends KernelTestCase
{
    use ChoosesTheGameOfTheRound;
    use StartsTheGame;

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

    #[TestDox('Un tour se génère sans rien écrire en base')]
    public function testARoundIsGeneratedWithoutWritingAnything(): void
    {
        $this->players('Alice', 'Bob', 'Chloé', 'David');

        $preview = $this->generate();

        self::assertSame(1, $preview->number);
        self::assertCount(2, $preview->pairing->duels);
        self::assertTrue($preview->pairing->isClean());
        // Le premier tour du round-robin du jeu, qui en compte trois à quatre
        // joueurs : c'est ce que le desk lit avant de publier (#123).
        self::assertSame(1, $preview->roundInGame);
        self::assertSame(3, $preview->gameRounds);

        // Rien n'est publié tant que le commissaire n'a pas tranché.
        self::assertSame([], $this->rounds());
        self::assertSame([], SpyBus::of(RoundPublished::class));
    }

    #[TestDox("L'aperçu porte de quoi s'écrire en français")]
    public function testThePreviewCarriesWhatItTakesToWriteItselfInFrench(): void
    {
        $this->players('Alice', 'Bob');

        $preview = $this->generate();
        $duel = $preview->pairing->duels[0];
        $camps = [$preview->nicknameOf($duel->a), $preview->nicknameOf($duel->b)];

        // L'ordre des deux camps est celui du cercle : le test regarde qui
        // s'oppose, pas qui est à gauche.
        \sort($camps);

        self::assertSame(['Alice', 'Bob'], $camps);
        self::assertSame(self::nextGame($this->event)->name, $preview->game->name);
    }

    #[TestDox('Un jeu donne autant de tours qu\'il faut pour que chacun affronte tous les autres')]
    public function testAGameGivesAsManyRoundsAsItTakesForEveryoneToMeetEveryoneElse(): void
    {
        $this->players('Alice', 'Bob', 'Chloé', 'David');

        $game = self::nextGame($this->event);
        $first = $this->publish($this->generate($game->id->toRfc4122()));

        // Les tours suivants se jouent au **même** jeu, sans qu'on le redemande :
        // le desk n'a plus de jeu à choisir tant que le round-robin dure.
        $second = $this->publish($this->generate());
        $third = $this->publish($this->generate());

        self::assertSame([1, 2, 3], \array_map(
            static fn (Round $round): int => $round->getNumber(),
            [$first, $second, $third],
        ));

        foreach ([$first, $second, $third] as $round) {
            self::assertTrue($round->getGameId()->equals($game->id));
        }

        // Quatre joueurs : trois tours de deux duels, et chaque paire une fois.
        $pairs = [];

        foreach ([...$first->getDuels(), ...$second->getDuels(), ...$third->getDuels()] as $duel) {
            $pair = [$duel->getParticipantA()->getNickname(), $duel->getParticipantB()?->getNickname() ?? ''];
            \sort($pair);
            $pairs[] = \implode('|', $pair);
        }

        self::assertCount(6, $pairs);
        self::assertSame($pairs, \array_values(\array_unique($pairs)));
    }

    #[TestDox('Un autre jeu est refusé tant que le round-robin courant n\'est pas publié')]
    public function testAnotherGameIsRefusedUntilTheCurrentRoundRobinIsPublished(): void
    {
        $this->players('Alice', 'Bob', 'Chloé', 'David');

        $started = self::nextGame($this->event);
        $this->publish($this->generate($started->id->toRfc4122()));

        $others = \array_values(\array_filter(
            self::getContainer()->get(CatalogueReaderInterface::class)->forDuels($this->event),
            static fn (CatalogueEntry $game): bool => !$game->id->equals($started->id),
        ));

        $this->expectException(InvalidRound::class);
        $this->expectExceptionMessage('n\'est pas terminé');

        $this->generate($others[0]->id->toRfc4122());
    }

    #[TestDox('Le round-robin terminé, le desk choisit un autre jeu')]
    public function testOnceTheRoundRobinIsOverTheDeskChoosesAnotherGame(): void
    {
        $this->players('Alice', 'Bob', 'Chloé', 'David');

        $first = self::nextGame($this->event);

        foreach ([1, 2, 3] as $ignored) {
            $this->publish($this->generate($first->id->toRfc4122()));
        }

        // Le jeu est consommé : il ne figure plus dans ce qui reste à jouer, et
        // le tour 4 en prend un autre.
        self::assertNotContains($first->id->toRfc4122(), \array_map(
            static fn (CatalogueEntry $game): string => $game->id->toRfc4122(),
            self::unplayedGames($this->event),
        ));

        $fourth = $this->publish($this->generate());

        self::assertSame(4, $fourth->getNumber());
        self::assertFalse($fourth->getGameId()->equals($first->id));
    }

    #[TestDox('Le desk ne choisit le jeu que parmi ceux qui restent à jouer')]
    public function testTheDeskOnlyChoosesAmongTheGamesLeftToPlay(): void
    {
        $this->players('Alice', 'Bob');

        $played = self::nextGame($this->event);
        $this->publish($this->generate($played->id->toRfc4122()));

        $left = \array_map(
            static fn (CatalogueEntry $game): string => $game->id->toRfc4122(),
            self::unplayedGames($this->event),
        );

        self::assertCount(7, $left);
        self::assertNotContains($played->id->toRfc4122(), $left);
    }

    #[TestDox('Un tour annulé de bout en bout garde son jeu consommé')]
    public function testARoundCancelledFromEndToEndKeepsItsGameConsumed(): void
    {
        $this->players('Alice', 'Bob');

        $game = self::nextGame($this->event);
        $round = $this->publish($this->generate($game->id->toRfc4122()));

        $cancel = self::getContainer()->get(CancelDuel::class);
        foreach ($round->getDuels() as $duel) {
            $cancel($duel, 'Terrain inondé.', true);
        }

        // Le jeu ne revient pas : c'est ce qui rend vraie la limite « autant de
        // tours que de jeux », et rien dans le MVP ne réannonce un duel.
        self::assertNotContains($game->id->toRfc4122(), \array_map(
            static fn (CatalogueEntry $left): string => $left->id->toRfc4122(),
            self::unplayedGames($this->event),
        ));

        $this->expectException(InvalidRound::class);
        $this->expectExceptionMessage('a déjà été joué');

        $this->generate($game->id->toRfc4122());
    }

    #[TestDox('Sans jeu de duel au catalogue, le refus le dit')]
    public function testWithoutADuelGameInTheCatalogueTheRefusalSaysSo(): void
    {
        $this->players('Alice', 'Bob');

        self::getContainer()->get(EntityManagerInterface::class)
            ->getConnection()->executeStatement("UPDATE game_game SET status = 'retired'");
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $this->expectException(InvalidRound::class);
        $this->expectExceptionMessage('Aucun jeu de duel');

        $this->generate(Uuid::v7()->toRfc4122());
    }

    #[TestDox('Un jeu déjà joué ne se rejoue pas')]
    public function testAGameAlreadyPlayedIsNotPlayedAgain(): void
    {
        $this->players('Alice', 'Bob');

        $game = self::nextGame($this->event);
        $this->publish($this->generate($game->id->toRfc4122()));

        $this->expectException(InvalidRound::class);
        $this->expectExceptionMessage('a déjà été joué');

        $this->generate($game->id->toRfc4122());
    }

    #[TestDox('Un jeu hors du catalogue des duels est refusé')]
    public function testAGameOutsideTheDuelCatalogueIsRefused(): void
    {
        $this->players('Alice', 'Bob');

        $this->expectException(InvalidRound::class);
        $this->expectExceptionMessage('plus au catalogue');

        $this->generate(Uuid::v7()->toRfc4122());
    }

    #[TestDox('Publier pose le tour, son jeu, et ses duels dans leur ordre de passage')]
    public function testPublishingLaysDownTheRoundItsGameAndItsDuelsInOrder(): void
    {
        $this->players('Alice', 'Bob', 'Chloé', 'David');

        $game = self::nextGame($this->event);
        $round = $this->publish($this->generate($game->id->toRfc4122()));

        self::assertSame(1, $round->getNumber());
        self::assertSame(RoundStatus::Published, $round->getStatus());
        self::assertNotNull($round->getPublishedAt());
        self::assertTrue($round->getGameId()->equals($game->id));
        self::assertCount(2, $round->getDuels());

        foreach ($round->getDuels() as $duel) {
            self::assertSame(DuelStatus::Announced, $duel->getStatus());
            self::assertNotNull($duel->getParticipantB());
            // Le jeu du tour est copié sur chaque duel, comme le format l'est
            // de la config : les deux restent justes si on relit plus tard.
            self::assertTrue($duel->getGameId()?->equals($game->id) ?? false);
            self::assertSame(2, $duel->getLegsToWin());
            self::assertSame(0, $duel->getScoreA());
            self::assertSame([], $duel->getRelaxations());
        }

        // Les duels s'enchaînent sur le terrain : ils sont numérotés de 1 à n
        // dans l'ordre de la grille.
        self::assertSame([1, 2], \array_map(
            static fn (Duel $duel): ?int => $duel->getPosition(),
            $round->getDuels(),
        ));
    }

    #[TestDox('Chaque duel annoncé ouvre son marché, amorcé par la maison')]
    public function testEveryAnnouncedDuelOpensItsMarketSeededByTheHouse(): void
    {
        $this->players('Alice', 'Bob', 'Chloé', 'David');

        $round = $this->publish($this->generate());

        self::assertCount(1, SpyBus::of(RoundPublished::class));
        self::assertCount(2, SpyBus::of(DuelAnnounced::class));

        $markets = self::getContainer()->get(MarketRepository::class);

        foreach ($round->getDuels() as $duel) {
            $market = $markets->findOneBySubject(SubjectType::Duel, $duel->getId(), MarketKind::Winner);

            self::assertNotNull($market);
            self::assertSame(MarketStatus::Open, $market->getStatus());

            // Les deux camps portent les pseudos, et l'identifiant qui permet
            // de refuser la mise d'un joueur du duel.
            self::assertSame(
                [$duel->getParticipantA()->getNickname(), $duel->getParticipantB()?->getNickname()],
                \array_map(static fn (Outcome $outcome): string => $outcome->getLabel(), $market->getOutcomes()),
            );
            self::assertTrue($market->involves($duel->getParticipantA()->getId()));
        }

        // Deux marchés, deux camps chacun, +5 d'amorce : quatre écritures.
        self::assertCount(4, self::getContainer()->get(LedgerEntryRepository::class)
            ->findBy(['kind' => LedgerKind::HouseSeed]));
    }

    #[TestDox('Un effectif impair donne un joker, qui passe mais n\'ouvre aucun marché')]
    public function testAnOddFieldGivesAJokerWhichPassesButOpensNoMarket(): void
    {
        $this->players('Alice', 'Bob', 'Chloé');

        $round = $this->publish($this->generate());
        $jokers = \array_values(\array_filter($round->getDuels(), static fn (Duel $duel): bool => $duel->isJoker()));

        // Trois joueurs : un duel, et le joker qui prend sa place dans la file
        // plutôt que de reposer quelqu'un (#123).
        self::assertCount(2, $round->getDuels());
        self::assertCount(1, $jokers);
        self::assertNull($jokers[0]->getParticipantB());

        // Il porte le jeu du tour et son rang de passage : il se joue.
        self::assertTrue($jokers[0]->getGameId()?->equals($round->getGameId()) ?? false);
        self::assertSame(1, $jokers[0]->getPosition());

        // Et il naît terminal : rien à annoncer, donc rien à ouvrir.
        self::assertSame(DuelStatus::Joker, $jokers[0]->getStatus());
        self::assertCount(1, SpyBus::of(DuelAnnounced::class));
        self::assertCount(1, self::getContainer()->get(MarketRepository::class)->findAll());
    }

    #[TestDox("Les marchés s'ouvrent tour par tour, pas tout le round-robin d'un coup")]
    public function testTheMarketsOpenRoundByRoundRatherThanAllAtOnce(): void
    {
        $this->players('Alice', 'Bob', 'Chloé', 'David');

        $markets = self::getContainer()->get(MarketRepository::class);

        // La fenêtre de paris est la file des duels d'**un** tour
        // (doc/03-flow-partie.md §4) : c'est pourquoi la publication reste tour
        // par tour même si le round-robin est connu d'avance (#123).
        $this->publish($this->generate());

        self::assertCount(2, $markets->findAll());

        $this->publish($this->generate());

        self::assertCount(4, $markets->findAll());
    }

    #[TestDox('Un forfait peut terminer un jeu par le bas, un retardataire le rouvrir')]
    public function testAWithdrawalCanEndAGameAndALatecomerCanReopenIt(): void
    {
        $this->players('Alice', 'Bob', 'Chloé', 'David', 'Ève');

        $game = self::nextGame($this->event);

        // Cinq joueurs : le cercle en demande cinq tours. Le desk en publie
        // quatre.
        foreach ([1, 2, 3, 4] as $ignored) {
            $this->publish($this->generate($game->id->toRfc4122()));
        }

        // Un forfait, et l'effectif tombe à quatre : la cible tombe à trois, que
        // les quatre tours publiés dépassent. Le jeu est terminé par le bas, et
        // le desk reprend la main sur le catalogue (#123).
        $this->participant('Ève')->withdraw();
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        self::assertFalse($this->generate()->game->id->equals($game->id));

        // Un retardataire entre, l'effectif remonte à cinq : la cible repasse à
        // cinq, et le round-robin du jeu se rouvre là où il s'était arrêté.
        $this->player('Farid', ParticipantRole::Player);

        $preview = $this->generate();

        self::assertTrue($preview->game->id->equals($game->id));
        self::assertSame(5, $preview->roundInGame);
        self::assertSame(5, $preview->gameRounds);
    }

    #[TestDox('Un spectateur ne joue pas')]
    public function testASpectatorDoesNotPlay(): void
    {
        $this->players('Alice', 'Bob');
        $this->player('Zoé', ParticipantRole::Spectator);

        $round = $this->publish($this->generate());

        self::assertCount(1, $round->getDuels());
        self::assertFalse($round->getDuels()[0]->opposes($this->participant('Zoé')));
    }

    #[TestDox("On n'apparie pas un tour à un seul joueur")]
    public function testARoundIsNotPairedForASingleplayer(): void
    {
        // Une partie se lance à deux participants, et n'apparie qu'à deux
        // **joueurs** : la spectatrice permet le lancement sans peupler le tour.
        $this->player('Zoé', ParticipantRole::Spectator);
        $this->players('Alice');

        $this->expectException(InvalidRound::class);
        $this->expectExceptionMessage('au moins deux joueurs');

        $this->generate();
    }

    #[TestDox("Le samedi s'arrête quand le catalogue est épuisé, pas quand les tours le sont")]
    public function testSaturdayStopsWhenTheCatalogueIsExhausted(): void
    {
        $this->players('Alice', 'Bob', 'Chloé');

        // Le catalogue ne borne plus les tours, il borne les **jeux** (#123) :
        // huit jeux de duel, trois tours chacun à trois joueurs, donc
        // vingt-quatre tours — et pas un vingt-cinquième.
        foreach (self::unplayedGames($this->event) as $game) {
            foreach ([1, 2, 3] as $ignored) {
                $this->publish($this->generate($game->id->toRfc4122()));
            }
        }

        self::assertCount(24, $this->rounds());
        self::assertSame([], self::unplayedGames($this->event));

        $this->expectException(InvalidRound::class);
        $this->expectExceptionMessage('Tous les jeux');

        $this->generate(Uuid::v7()->toRfc4122());
    }

    #[TestDox('Un aperçu dont le jeu a quitté le catalogue ne se publie pas')]
    public function testAPreviewWhoseGameHasLeftTheCatalogueIsNotPublished(): void
    {
        $this->players('Alice', 'Bob');

        $game = self::nextGame($this->event);
        $preview = $this->generate($game->id->toRfc4122());

        // L'aperçu vit en session entre les deux gestes, et le jeu a quitté le
        // catalogue entre-temps. Le retrait se pose ici sur l'entité, et non par
        // `RetireGame` : le catalogue est figé au lancement (ADR-017), donc le
        // service refuserait. Ce que la garde protège, c'est la publication —
        // elle ne présume pas de la façon dont le jeu est sorti.
        $retired = self::getContainer()->get(GameRepository::class)->find($game->id);
        self::assertInstanceOf(Game::class, $retired);
        $retired->retire();
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $this->expectException(InvalidRound::class);
        $this->expectExceptionMessage('plus au catalogue');

        $this->publish($preview);
    }

    #[TestDox('Un aperçu déjà publié ne se publie pas deux fois')]
    public function testAPreviewAlreadyPublishedIsNotPublishedTwice(): void
    {
        $this->players('Alice', 'Bob');

        $preview = $this->generate();
        $this->publish($preview);

        $this->expectException(InvalidRound::class);
        $this->expectExceptionMessage('déjà publié');

        $this->publish($preview);
    }

    #[TestDox("Un joueur parti entre l'aperçu et la publication arrête le tour")]
    public function testAPlayerGoneBetweenThePreviewAndThePublicationStopsTheRound(): void
    {
        $this->players('Alice', 'Bob');

        $preview = $this->generate();

        $this->participant('Bob')->withdraw();
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $this->expectException(InvalidRound::class);
        $this->expectExceptionMessage('Régénère');

        $this->publish($preview);
    }

    #[TestDox('On ne publie pas un tour dans une phase déjà close')]
    public function testARoundIsNotPublishedIntoAnAlreadyClosedPhase(): void
    {
        $this->players('Alice', 'Bob');

        $preview = $this->generate();

        // La phase des duels est terminée : publier maintenant poserait des
        // duels annoncés et débiterait l'amorce de la maison sur des marchés
        // qu'aucune clôture ne repasserait jamais annuler.
        $phase = $this->phaseAt(0);
        $phase->close();
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $this->expectException(InvalidRound::class);
        $this->expectExceptionMessage('close');

        $this->publish($preview);
    }

    #[TestDox('Une phase de duels seulement à venir laisse publier')]
    public function testADuelsPhaseThatIsMerelyPendingStillLetsYouPublish(): void
    {
        // Le programme de l'édition 2 ouvre sur les duels : sa phase de duels
        // est active dès le lancement. Pour voir la permissivité de la garde,
        // il faut un programme qui commence ailleurs — ici un vote, puis les
        // duels. Le commissaire a pris de l'avance sur son propre programme,
        // et on ne refuse que ce qui est certainement faux.
        $event = $this->otherProgramme();

        $preview = self::getContainer()->get(GenerateRound::class)(
            $event,
            self::getContainer()->get(UnplayedGames::class)->of($event)[0]->id->toRfc4122(),
        );

        $duels = $event->getPhases()[1];

        self::assertInstanceOf(Phase::class, $duels);
        self::assertSame(PhaseStatus::Pending, $duels->getStatus());
        self::assertCount(1, self::getContainer()->get(PublishRound::class)($event, $preview)->getDuels());
    }

    /**
     * Une seconde partie, dont le programme n'ouvre pas sur les duels : un vote
     * d'abord, les duels ensuite. Deux joueurs, un jeu de duel au catalogue,
     * et la partie lancée — donc sur le vote.
     */
    private function otherProgramme(): Event
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $event = new Event('Olympiade du soir', 'essai', 'olympiade-du-soir', 'Europe/Paris', new \DateTimeImmutable('2026-10-10 10:00'), null, JoinCode::random());
        $event->open();
        $entityManager->persist($event);

        $entityManager->persist(new Phase($event, 1, PhaseKind::Vote, 'Le vote d\'abord', new \DateTimeImmutable('2026-10-10 10:00'), ['scope' => 'duel_games']));
        $entityManager->persist(new Phase($event, 2, PhaseKind::Duels, 'Les duels ensuite', new \DateTimeImmutable('2026-10-10 11:00')));

        $game = new Game($event, 'Le lancer de bouchon', 'un bouchon', 'le plus loin gagne', 'distance', GameFormat::Duel, 5);
        $game->approve();
        $entityManager->persist($game);

        foreach (['Ada', 'Blaise'] as $nickname) {
            $entityManager->persist(new Participant($event, Nickname::fromString($nickname), 'renard', ParticipantRole::Player));
        }

        $entityManager->flush();

        self::startTheGame($event);

        return $event;
    }

    #[TestDox('Une manche se rattache à son duel et à son vainqueur')]
    public function testALegAttachesToItsDuelAndItsWinner(): void
    {
        $this->players('Alice', 'Bob');

        $duel = $this->publish($this->generate())->getDuels()[0];
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $leg = new Leg($duel, 1, $duel->getParticipantA(), $this->participant('Bob'), 12, 9);
        $entityManager->persist($leg);
        $entityManager->flush();
        $entityManager->clear();

        $relu = $entityManager->find(Duel::class, $duel->getId());
        self::assertInstanceOf(Duel::class, $relu);
        self::assertCount(1, $relu->getLegs());
        self::assertSame(1, $relu->getLegs()[0]->getNumber());
        self::assertSame(12, $relu->getLegs()[0]->getScoreA());
        self::assertSame('Bob', $relu->getLegs()[0]->getRecordedBy()?->getNickname());
    }

    /**
     * Un tour composé, sans rien écrire : sur le jeu demandé, ou sur celui que
     * le programme désigne — la continuation du round-robin courant, sinon le
     * premier jeu qui reste.
     */
    private function generate(?string $gameId = null): RoundPreview
    {
        return self::getContainer()->get(GenerateRound::class)($this->event, $gameId);
    }

    private function publish(RoundPreview $preview): Round
    {
        return self::getContainer()->get(PublishRound::class)($this->event, $preview);
    }

    /**
     * @return list<Round>
     */
    private function rounds(): array
    {
        return self::getContainer()->get(RoundRepository::class)->of($this->event);
    }

    /**
     * La salle est pleine, et le commissaire lance la partie.
     *
     * Les deux gestes tiennent ensemble depuis #96 : un tour n'existe pas
     * avant le lancement, donc une classe qui parle de tours part d'une partie
     * lancée. Ce que la garde refuse avant, c'est `BeforeTheStartTest` qui le
     * regarde.
     */
    private function players(string ...$nicknames): void
    {
        foreach ($nicknames as $nickname) {
            $this->player($nickname, ParticipantRole::Player);
        }

        self::startTheGame($this->event);
    }

    private function player(string $nickname, ParticipantRole $role): Participant
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $participant = new Participant($this->event, Nickname::fromString($nickname), 'renard', $role);
        $entityManager->persist($participant);
        $entityManager->flush();

        return $participant;
    }

    private function participant(string $nickname): Participant
    {
        $participant = self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Participant::class)
            ->findOneBy(['nicknameKey' => Nickname::fromString($nickname)->key]);

        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }

    /** La n-ième phase du programme, sans détour par un accès nullable. */
    private function phaseAt(int $index): Phase
    {
        $phase = $this->event->getPhases()[$index];
        self::assertInstanceOf(Phase::class, $phase);

        return $phase;
    }
}
