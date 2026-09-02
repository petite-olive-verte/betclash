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
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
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
use App\Module\Duels\Service\GenerateRound;
use App\Module\Duels\Service\PublishRound;
use App\Tests\Support\SpyBus;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Générer un tour, le publier, et ce que la publication déclenche
 * (MVP-13, doc/03-flow-partie.md §4).
 *
 * L'appariement lui-même a ses tests unitaires (`SwissPairingTest`) : ici on
 * regarde ce que la base et le bus en font — les duels posés, les marchés
 * ouverts derrière, et les refus qui protègent le commissaire.
 */
final class RoundTest extends KernelTestCase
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

    #[TestDox('Un tour se génère sans rien écrire en base')]
    public function testARoundIsGeneratedWithoutWritingAnything(): void
    {
        $this->players('Alice', 'Bob', 'Chloé', 'David');

        $preview = $this->generate();

        self::assertSame(1, $preview->number);
        self::assertCount(2, $preview->pairing->duels);
        self::assertNull($preview->pairing->bye);
        self::assertTrue($preview->pairing->isClean());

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

        // L'ordre des deux camps est celui du classement, que l'aléa seedé
        // tranche au premier tour : le test regarde qui s'oppose, pas qui est à
        // gauche.
        \sort($camps);

        self::assertSame(['Alice', 'Bob'], $camps);
        self::assertContains($preview->gameNameOf($duel->gameId), [
            'Chamboule-tout', 'Curling de table', 'Fléchettes molles', "Lancer d'anneaux",
            'Mölkky', 'Palet breton', 'Puissance 4 géant', "Tir à l'élastique",
        ]);
    }

    #[TestDox('Publier pose le tour, ses duels et leurs terrains')]
    public function testPublishingLaysDownTheRoundItsDuelsAndTheirTables(): void
    {
        $this->players('Alice', 'Bob', 'Chloé', 'David');

        $round = $this->publish($this->generate());

        self::assertSame(1, $round->getNumber());
        self::assertSame(RoundStatus::Published, $round->getStatus());
        self::assertNotNull($round->getPublishedAt());
        self::assertCount(2, $round->getDuels());

        foreach ($round->getDuels() as $duel) {
            self::assertSame(DuelStatus::Announced, $duel->getStatus());
            self::assertNotNull($duel->getParticipantB());
            self::assertNotNull($duel->getGameId());
            self::assertStringStartsWith('Terrain ', (string) $duel->getTableLabel());
            // Le format est copié de la config : le duel reste juste si
            // l'édition change d'avis en cours de week-end.
            self::assertSame(2, $duel->getLegsToWin());
            self::assertSame(0, $duel->getScoreA());
            self::assertSame([], $duel->getRelaxations());
        }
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

    #[TestDox('Un effectif impair donne un bye, qui n\'ouvre aucun marché')]
    public function testAnOddFieldGivesAByeWhichOpensNoMarket(): void
    {
        $this->players('Alice', 'Bob', 'Chloé');

        $preview = $this->generate();

        self::assertNotNull($preview->pairing->bye);

        $round = $this->publish($preview);
        $byes = \array_values(\array_filter($round->getDuels(), static fn (Duel $duel): bool => $duel->isBye()));

        // Trois joueurs : un duel, et l'exempt qui garde sa ligne.
        self::assertCount(2, $round->getDuels());
        self::assertCount(1, $byes);
        self::assertNull($byes[0]->getParticipantB());
        self::assertNull($byes[0]->getGameId());
        self::assertCount(1, SpyBus::of(DuelAnnounced::class));
        self::assertCount(1, self::getContainer()->get(MarketRepository::class)->findAll());
    }

    #[TestDox("Le tour suivant n'oppose personne deux fois")]
    public function testTheNextRoundPitsNobodyTwice(): void
    {
        $this->players('Alice', 'Bob', 'Chloé', 'David');

        $first = $this->publish($this->generate());
        $second = $this->publish($this->generate());

        self::assertSame(2, $second->getNumber());

        $pairs = [];
        $games = [];

        foreach ([...$first->getDuels(), ...$second->getDuels()] as $duel) {
            $left = $duel->getParticipantA()->getNickname();
            $right = $duel->getParticipantB()?->getNickname() ?? '';
            $pairs[] = $left < $right ? $left.'|'.$right : $right.'|'.$left;
            $games[] = $left.'|'.$duel->getGameId()?->toRfc4122();
            $games[] = $right.'|'.$duel->getGameId()?->toRfc4122();
        }

        self::assertSame($pairs, \array_unique($pairs));
        self::assertSame($games, \array_unique($games));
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
        $this->players('Alice');

        $this->expectException(InvalidRound::class);
        $this->expectExceptionMessage('au moins deux joueurs');

        $this->generate();
    }

    #[TestDox("On ne publie pas plus de tours que l'édition n'en compte")]
    public function testNoMoreRoundsArePublishedThanTheEditionCounts(): void
    {
        $this->players('Alice', 'Bob', 'Chloé', 'David');

        for ($i = 0; $i < 5; ++$i) {
            $this->publish($this->generate());
        }

        $this->expectException(InvalidRound::class);
        $this->expectExceptionMessage('5 tours');

        $this->generate();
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
        $phase->activate();
        $phase->close();
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $this->expectException(InvalidRound::class);
        $this->expectExceptionMessage('close');

        $this->publish($preview);
    }

    #[TestDox('Une phase de duels seulement à venir laisse publier')]
    public function testADuelsPhaseThatIsMerelyPendingStillLetsYouPublish(): void
    {
        $this->players('Alice', 'Bob');

        // On ne refuse que ce qui est certainement faux : un commissaire qui
        // n'a pas encore lancé la partie ne doit pas se retrouver bloqué.
        self::assertCount(1, $this->publish($this->generate())->getDuels());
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

    /** Un tour composé, sans rien écrire. */
    private function generate(): RoundPreview
    {
        return self::getContainer()->get(GenerateRound::class)($this->event);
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

    private function players(string ...$nicknames): void
    {
        foreach ($nicknames as $nickname) {
            $this->player($nickname, ParticipantRole::Player);
        }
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
