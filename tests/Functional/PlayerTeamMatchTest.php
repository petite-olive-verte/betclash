<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Repository\MarketRepository;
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
use App\Module\Teams\Domain\TeamMatchStatus;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Entity\TeamMember;
use App\Module\Teams\Repository\TeamMatchRepository;
use App\Module\Teams\Repository\TeamRepository;
use App\Module\Teams\Service\RecordTeamMatchLeg;
use App\Tests\Support\Avatars;
use App\Tests\Support\PublishesTeamRounds;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;

/**
 * Le dimanche sur le téléphone (MVP-22).
 *
 * Deux cartes, une seule règle : il ne se joue qu'un match à la fois
 * (doc/12-glossaire.md), et la salle se répartit autour de lui — les deux
 * camps jouent, tous les autres sont le public (« Rotation :
 * `public = teams − {a, b}` »). Le téléphone dit donc à chacun de quel côté
 * il est, et n'invite à parier que ceux qui en ont le droit
 * (doc/06-paris-et-cotes.md §5).
 *
 * Deux équipes de deux, un match, et Sonia qui n'est dans aucune : le public
 * existe.
 */
final class PlayerTeamMatchTest extends WebTestCase
{
    use PublishesTeamRounds;

    private KernelBrowser $client;

    private string $code;

    /**
     * Les cookies de chaque téléphone entré dans la partie.
     *
     * @var array<string, array<array-key, Cookie>>
     */
    private array $phones = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $event = self::getContainer()->get(OlympiadeFixtures::class)->load();
        $this->code = $event->getJoinCode()->value;

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();

        foreach (['Alice', 'Malo', 'Zoé', 'Lina', 'Sonia'] as $nickname) {
            $this->joins($nickname);
            $this->client->getCookieJar()->clear();
        }

        $this->composes(['Alice', 'Malo'], ['Zoé', 'Lina']);
    }

    #[TestDox("Avant le dimanche, aucun match ne prend la tête de l'écran")]
    public function testBeforeSundayNoMatchTakesTheHeadOfTheScreen(): void
    {
        $this->signsIn('Malo');

        $this->client->request('GET', '/e/'.$this->code);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('#ton-match', '');
    }

    #[TestDox("Un membre d'un des deux camps lit « ton match », son adversaire et son jeu")]
    public function testAMemberOfOneOfTheTwoCampsReadsTheirMatchOpponentAndGame(): void
    {
        $this->reachesTheTeamMatchesPhase();
        $this->signsIn('Malo');

        $this->client->request('GET', '/e/'.$this->code);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#ton-match', 'Ton match');
        self::assertSelectorTextContains('#ton-match', 'Équipe Alice');
        self::assertSelectorTextContains('#ton-match', 'Équipe Zoé');
    }

    #[TestDox("Un membre d'un camp n'est pas invité à parier sur son propre match")]
    public function testAMemberOfACampIsNotInvitedToBetOnTheirOwnMatch(): void
    {
        $this->reachesTheTeamMatchesPhase();
        $this->signsIn('Alice');

        $this->client->request('GET', '/e/'.$this->code);

        self::assertSelectorNotExists('#ton-match a[href*="/market/"]');
    }

    #[TestDox('Qui ne joue pas ce match est du public, et le bouton le mène au marché')]
    public function testWhoeverIsNotPlayingIsPartOfTheCrowdAndTheButtonLeadsToTheMarket(): void
    {
        $this->reachesTheTeamMatchesPhase();
        $this->signsIn('Sonia');

        $this->client->request('GET', '/e/'.$this->code);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#ton-match', 'Tu es public');
        self::assertSelectorExists('#ton-match a[href="/e/'.$this->code.'/market/'.$this->market()->getId()->toRfc4122().'"]');
    }

    #[TestDox('Quand le match est joué, son équipe en lit le verdict')]
    public function testWhenTheMatchIsPlayedTheirTeamReadsTheVerdict(): void
    {
        $this->reachesTheTeamMatchesPhase();
        $winner = $this->settlesTheMatch();

        $this->signsIn($winner);
        $this->client->request('GET', '/e/'.$this->code);

        self::assertSelectorTextContains('#ton-match', 'Ton match — terminé');
        self::assertSelectorTextContains('#ton-match', 'Ton équipe gagne');
    }

    #[TestDox('Le match du dimanche chasse le verdict du duel de la veille')]
    public function testTheSundayMatchDrivesOutYesterdaysDuelVerdict(): void
    {
        $winner = $this->settlesADuel();
        $this->signsIn($winner);

        // Samedi soir : la carte du duel tient la tête de l'écran, faute de
        // tour publié depuis.
        $this->client->request('GET', '/e/'.$this->code);
        self::assertSelectorTextContains('#ton-duel', 'Ton duel');

        $this->reachesTheTeamMatchesPhase();

        $this->client->request('GET', '/e/'.$this->code);
        self::assertSelectorTextSame('#ton-duel', '');
        self::assertSelectorTextContains('#ton-match', 'Match 1');
    }

    #[TestDox('Le verdict tenu garde le téléphone, jusqu\'au coup d\'envoi du match suivant')]
    public function testTheHeldVerdictKeepsThePhoneUntilTheNextMatchKicksOff(): void
    {
        // Une troisième équipe, pour que la rotation change de camps d'un tour
        // au suivant : un tour à trois équipes ne porte qu'un match, et la
        // troisième se repose (#148).
        $this->joins('Théo');
        $this->client->getCookieJar()->clear();
        $this->composes(['Théo']);

        // La chronologie du dimanche, dans l'ordre où elle se vit : un tour
        // publié, son match réglé, puis le tour suivant publié. Publier les
        // deux d'avance ne jouerait pas le chemin réel.
        $this->reachesTheTeamMatchesPhase();
        $first = $this->onlyMatch();

        $this->settlesMatch($first);

        // Le mur et les téléphones lisent la même règle : la salle et les
        // écrans ne doivent pas dire deux choses différentes (#146). Le public
        // comme les deux camps le lisent, d'où les trois téléphones — Sonia,
        // qui n'est dans aucune équipe, et les capitaines des deux camps.
        $phones = [
            'Sonia',
            \str_replace('Équipe ', '', $first->getTeamA()->getName()),
            \str_replace('Équipe ', '', $first->getTeamB()->getName()),
        ];

        foreach ($phones as $nickname) {
            $this->assertPhoneShows($nickname, $first);
        }

        // Publier le tour suivant ne relâche rien : seul le coup d'envoi le
        // fait (ADR-030). Entre l'annonce et la première manche, le téléphone
        // reste donc sur le verdict.
        $next = $this->nextMatchOfAFreshRound($first);

        foreach ($phones as $nickname) {
            $this->assertPhoneShows($nickname, $first);
        }

        self::getContainer()->get(RecordTeamMatchLeg::class)($next, $next->getTeamA());

        foreach ($phones as $nickname) {
            $this->assertPhoneShows($nickname, $next);
        }
    }

    #[TestDox('La première manche saisie ferme le guichet sur le téléphone du public')]
    public function testTheFirstRecordedLegClosesTheWindowOnTheCrowdPhone(): void
    {
        $this->reachesTheTeamMatchesPhase();
        $this->signsIn('Sonia');

        $this->client->request('GET', '/e/'.$this->code);
        self::assertSelectorTextContains('#ton-match', 'Parie sur ce match');

        $this->recordsALeg();

        $this->client->request('GET', '/e/'.$this->code);
        self::assertSelectorTextContains('#ton-match', 'Les paris sont fermés');
    }

    /**
     * Le match du dimanche joué jusqu'au verdict, gagné par son premier camp,
     * dont on rend le capitaine — le nom d'une équipe est le sien.
     */
    private function settlesTheMatch(): string
    {
        $match = $this->theMatch();

        while (TeamMatchStatus::Settled !== $match->getStatus()) {
            self::getContainer()->get(RecordTeamMatchLeg::class)($match, $match->getTeamA());
        }

        return \str_replace('Équipe ', '', $match->getTeamA()->getName());
    }

    /**
     * Un duel de samedi joué jusqu'au verdict, et le pseudo de son vainqueur.
     */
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

    /** Une manche du match du dimanche, comme le greffier la saisit. */
    private function recordsALeg(): void
    {
        $match = $this->theMatch();

        self::getContainer()->get(RecordTeamMatchLeg::class)($match, $match->getTeamA());
    }

    /**
     * Le téléphone de ce pseudo-là parle-t-il de ce match-là ?
     *
     * On observe les deux noms d'équipe, et non le numéro : la carte d'un camp
     * dit « Ton match », celle du public dit « Match n ». Les noms, eux, sont
     * dans les deux, et une paire ne se répète pas dans un round robin.
     */
    private function assertPhoneShows(string $nickname, TeamMatch $match): void
    {
        $this->signsIn($nickname);
        $this->client->request('GET', '/e/'.$this->code);

        foreach ([$match->getTeamA()->getName(), $match->getTeamB()->getName()] as $name) {
            self::assertSelectorTextContains('#ton-match', $name);
        }
    }

    /** Le seul match du dimanche à ce stade : un tour, trois équipes. */
    private function onlyMatch(): TeamMatch
    {
        $matches = self::getContainer()->get(TeamMatchRepository::class)->ofEvent($this->event());
        self::assertCount(1, $matches);

        return $matches[0];
    }

    /**
     * Le tour d'équipes suivant publié, et le match qu'il porte.
     *
     * `number` est continu d'un tour au suivant (#148) : ce match est bien le
     * suivant dans l'ordre de passage.
     */
    private function nextMatchOfAFreshRound(TeamMatch $previous): TeamMatch
    {
        $published = self::publishTeamRounds($this->event());
        self::assertCount(1, $published);

        $next = $published[0];

        // Les deux matchs doivent opposer des camps différents, sans quoi « le
        // téléphone a suivi » serait indistinguable de « le téléphone n'a pas
        // bougé » : les deux cartes se lisent par le nom des équipes.
        self::assertNotSame(
            $this->campsOf($previous),
            $this->campsOf($next),
        );

        return $next;
    }

    /**
     * Les deux camps d'un match, triés : une revanche aux camps inversés est la
     * même rencontre.
     *
     * @return list<string>
     */
    private function campsOf(TeamMatch $match): array
    {
        $camps = [$match->getTeamA()->getId()->toRfc4122(), $match->getTeamB()->getId()->toRfc4122()];
        \sort($camps);

        return $camps;
    }

    /** Ce match-là joué jusqu'au verdict, gagné par son premier camp. */
    private function settlesMatch(TeamMatch $match): void
    {
        while (TeamMatchStatus::Settled !== $match->getStatus()) {
            self::getContainer()->get(RecordTeamMatchLeg::class)($match, $match->getTeamA());
        }
    }

    /** Le seul match du round robin : deux équipes n'en font qu'un. */
    private function theMatch(): TeamMatch
    {
        $matches = self::getContainer()->get(TeamMatchRepository::class)->ofEvent($this->event());
        self::assertCount(1, $matches);

        return $matches[0];
    }

    /**
     * Le programme jusqu'au dimanche matin, puis un tour d'équipes publié.
     *
     * Un tour d'équipes fait jouer chaque équipe une fois : à deux équipes il
     * porte un match, à trois il en porte un et la troisième se repose (#148).
     */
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
        // la publication d'un tour d'équipes (#148), et son marché au moment
        // des paris (#294).
        self::publishTeamRounds($event, withBets: true);
    }

    private function market(): Market
    {
        $matches = self::getContainer()->get(TeamMatchRepository::class)->ofEvent($this->event());
        self::assertCount(1, $matches);

        $market = self::getContainer()->get(MarketRepository::class)
            ->findOneBySubject(SubjectType::TeamMatch, $matches[0]->getId(), MarketKind::Winner);
        self::assertInstanceOf(Market::class, $market);

        return $market;
    }

    /**
     * @param list<string> ...$rosters
     */
    private function composes(array ...$rosters): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        // Le rang reprend après les équipes déjà posées : un appel de plus
        // ajoute une équipe, il ne renumérote pas celles d'avant.
        $seed = \count(self::getContainer()->get(TeamRepository::class)->ofEvent($this->event())) + 1;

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

    /** Reprendre le téléphone de quelqu'un, sans le faire rentrer à nouveau. */
    private function signsIn(string $nickname): void
    {
        $jar = $this->client->getCookieJar();
        $jar->clear();

        foreach ($this->phones[$nickname] as $cookie) {
            $jar->set($cookie);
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

        self::assertResponseIsSuccessful();

        $this->phones[$nickname] = $this->client->getCookieJar()->all();
    }
}
