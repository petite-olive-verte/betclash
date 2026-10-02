<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Duels\Domain\DuelStatus;
use App\Module\Duels\Service\GenerateRound;
use App\Module\Duels\Service\PublishRound;
use App\Module\Duels\Service\RecordLeg;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Entity\TeamMember;
use App\Module\Teams\Repository\TeamMatchRepository;
use App\Module\Teams\Service\CancelTeamMatch;
use App\Module\Teams\Service\RecordTeamMatchLeg;
use App\Shared\Realtime\Topic;
use App\Tests\Support\Avatars;
use App\Tests\Support\PublishesTeamRounds;
use App\Tests\Support\SpyHub;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Le dimanche arrive tout seul sur les écrans (MVP-22,
 * doc/07-temps-reel.md §3).
 *
 * La carte du match est **orientée** — « ton match » d'un côté, « tu es
 * public » de l'autre — elle ne peut donc pas voyager sur un canal public :
 * elle part sur celui de chaque participant, comme « ton duel ». Le mur, lui,
 * reçoit sa vue entière sur `state`, par le chemin que MVP-21 a déjà posé.
 *
 * Trois équipes de deux : trois matchs, et de quoi vérifier qu'une annonce en
 * série ne fait pas trois salves sur chaque téléphone.
 */
final class TeamMatchRealtimeTest extends WebTestCase
{
    use PublishesTeamRounds;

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

        foreach (['Alice', 'Malo', 'Zoé', 'Lina', 'Théo', 'Nour', 'Sonia'] as $nickname) {
            $this->joins($nickname);
        }

        $this->composes(['Alice', 'Malo'], ['Zoé', 'Lina'], ['Théo', 'Nour']);
    }

    #[TestDox("L'ouverture du dimanche pose la carte sur chaque téléphone, une fois")]
    public function testOpeningSundayPutsTheCardOnEachPhoneOnce(): void
    {
        $this->reachesTheTeamMatchesPhase();

        // Trois matchs sont annoncés d'un coup : c'est le match élu qui pousse,
        // pas chacun d'eux.
        self::assertCount(1, $this->pushedTo('Sonia'));
        self::assertStringContainsString('target="ton-match"', $this->pushedTo('Sonia')[0]->getData());
    }

    #[TestDox('Une manche saisie tourne la carte du côté de chacun')]
    public function testARecordedLegTurnsTheCardTowardsEachReader(): void
    {
        $this->reachesTheTeamMatchesPhase();
        SpyHub::forget();

        $match = $this->firstMatch();
        $this->records($match, 'a');

        // L'un des deux camps joue, Sonia n'a pas d'équipe et regarde : le
        // même fait, deux cartes.
        $player = $this->pushedTo($this->captainOf($match))[0]->getData();
        self::assertStringContainsString('Ton match', $player);
        self::assertStringContainsString('1 – 0', $player);
        self::assertStringContainsString('Tu es public', $this->pushedTo('Sonia')[0]->getData());
    }

    #[TestDox('Ce qui part vide la carte du duel de la veille, arbitrée comme la page')]
    public function testWhatIsPushedEmptiesYesterdaysDuelCardArbitratedLikeThePage(): void
    {
        // Ce joueur a gagné son duel de samedi : sur un téléphone resté
        // ouvert, sa carte de verdict tient encore la tête de l'écran.
        $winner = $this->settlesADuel();
        SpyHub::forget();

        $this->reachesTheTeamMatchesPhase();

        $pushed = $this->pushedTo($winner)[0]->getData();

        // Un `replace` ne touche que sa propre cible : sans le second flux, le
        // verdict de samedi resterait au-dessus du match du jour.
        self::assertStringContainsString('target="ton-match"', $pushed);
        self::assertStringContainsString('target="ton-duel"', $pushed);
        self::assertStringNotContainsString('Ton duel', $pushed);
    }

    #[TestDox('Le mur reçoit la vue du match, sans ordre de rechargement')]
    public function testTheWallReceivesTheMatchViewWithoutAReloadOrder(): void
    {
        $this->reachesTheTeamMatchesPhase();
        SpyHub::forget();

        $this->records($this->firstMatch(), 'a');

        $published = SpyHub::on(Topic::state($this->event()->getId()));
        self::assertNotEmpty($published);
        self::assertStringContainsString('target="master-view"', $published[0]->getData());
        self::assertStringNotContainsString('<turbo-stream action="refresh"', $published[0]->getData());
    }

    #[TestDox('Un match annulé repeint le mur et les téléphones')]
    public function testACancelledMatchRepaintsTheWallAndThePhones(): void
    {
        $this->reachesTheTeamMatchesPhase();
        SpyHub::forget();

        self::getContainer()->get(CancelTeamMatch::class)($this->firstMatch(), 'Une équipe est incomplète.');

        self::assertNotEmpty(SpyHub::on(Topic::state($this->event()->getId())));
        // Le match élu n'est plus le même : le téléphone doit l'apprendre.
        self::assertStringContainsString('Match 2', $this->pushedTo('Sonia')[0]->getData());
    }

    /**
     * Ce qui est parti sur le canal privé de ce joueur.
     *
     * @return list<\Symfony\Component\Mercure\Update>
     */
    private function pushedTo(string $nickname): array
    {
        return SpyHub::on(Topic::participant(
            $this->event()->getId(),
            $this->participant($nickname)->getId(),
        ));
    }

    private function reachesTheTeamMatchesPhase(): void
    {
        $event = $this->event();
        $phases = self::getContainer()->get(ChangePhase::class);

        if (null === $event->getActivePhase()) {
            $phases->start($event);
        }

        while (PhaseKind::TeamMatches !== $event->getActivePhase()?->getKind()) {
            $phases->next($event);
        }

        // Le dimanche ne pose plus rien à l'activation : les matchs naissent à
        // la publication d'un tour d'équipes (#148).
        self::publishTeamRounds($event, 3);
    }

    /** Un duel de samedi joué jusqu'au verdict, et le pseudo de son vainqueur. */
    private function settlesADuel(): string
    {
        self::getContainer()->get(ChangePhase::class)->start($this->event());

        $event = $this->event();
        $preview = self::getContainer()->get(GenerateRound::class)($event);
        $round = self::getContainer()->get(PublishRound::class)($event, $preview);

        foreach ($round->getDuels() as $duel) {
            if (!$duel->getParticipantB() instanceof Participant) {
                continue;
            }

            $winner = $duel->getParticipantA();

            while (DuelStatus::Settled !== $duel->getStatus()) {
                self::getContainer()->get(RecordLeg::class)($duel, $winner);
            }

            return $winner->getNickname();
        }

        self::fail('Le tour publié n\'a aucun duel à jouer.');
    }

    /** Une manche pour l'un des deux camps, comme le greffier la saisit. */
    private function records(TeamMatch $match, string $camp): void
    {
        self::getContainer()->get(RecordTeamMatchLeg::class)(
            $match,
            'a' === $camp ? $match->getTeamA() : $match->getTeamB(),
        );
    }

    /** Le capitaine du premier camp — le nom d'une équipe est le sien. */
    private function captainOf(TeamMatch $match): string
    {
        return \str_replace('Équipe ', '', $match->getTeamA()->getName());
    }

    private function firstMatch(): TeamMatch
    {
        $matches = self::getContainer()->get(TeamMatchRepository::class)->ofEvent($this->event());
        self::assertCount(3, $matches);

        return $matches[0];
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
