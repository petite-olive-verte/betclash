<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Domain\Exception\BetRefused;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Entity\Outcome;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Betting\Service\PlaceBet;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamMember;
use App\Module\Teams\Repository\TeamMatchRepository;
use App\Tests\Support\Avatars;
use App\Tests\Support\PublishesTeamRounds;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;

/**
 * Parier sur un match d'équipe (MVP-21, doc/06-paris-et-cotes.md §5 :
 * « pas sur le match de son équipe (membre de a ou b) »).
 *
 * La règle n'est pas celle du duel élargie : un camp d'équipe ne porte pas de
 * joueur, il porte une équipe, et rien dans le marché ne dit qui en est
 * membre. Deux endroits doivent donc apprendre la même chose — le service qui
 * refuse, et la page qui grise avant qu'on essaie. Les tester ensemble est le
 * but de ce fichier : l'un sans l'autre, c'est un joueur qui découvre la règle
 * en la heurtant.
 *
 * Deux équipes de deux, un match, et deux témoins hors équipes : Sonia n'est
 * dans aucune, et le public existe.
 */
final class TeamMatchBettingTest extends WebTestCase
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

        // La partie se relit du conteneur courant : le noyau redémarre à
        // chaque requête du client, et l'objet rendu par les fixtures n'y est
        // plus rattaché.
        $this->composes(['Alice', 'Malo'], ['Zoé', 'Lina']);
        $this->reachesTheTeamMatchesPhase();
    }

    #[TestDox('Un membre de l\'équipe A ne parie pas sur le match de son équipe')]
    public function testAMemberOfTeamADoesNotBetOnTheirOwnTeamMatch(): void
    {
        $this->expectException(BetRefused::class);
        $this->expectExceptionMessage('C\'est le match de ton équipe');

        $this->bets('Malo', 'Équipe Alice', 10);
    }

    #[TestDox('Un membre de l\'équipe adverse ne parie pas davantage, ni pour ni contre')]
    public function testAMemberOfTheOpposingTeamDoesNotBetEither(): void
    {
        $this->expectException(BetRefused::class);

        $this->bets('Lina', 'Équipe Alice', 10);
    }

    #[TestDox('Le capitaine est un membre comme un autre : il ne parie pas non plus')]
    public function testTheCaptainIsAMemberLikeAnyOtherAndDoesNotBetEither(): void
    {
        $this->expectException(BetRefused::class);

        $this->bets('Alice', 'Équipe Zoé', 10);
    }

    #[TestDox('Un joueur sans équipe est du public : il parie')]
    public function testAPlayerWithoutATeamIsPartOfTheCrowdAndBets(): void
    {
        $bet = $this->bets('Sonia', 'Équipe Alice', 10);

        self::assertSame(10, $bet);
    }

    #[TestDox('Le public choisit une équipe et s\'y tient')]
    public function testTheCrowdPicksOneTeamAndSticksWithIt(): void
    {
        $this->bets('Sonia', 'Équipe Alice', 10);

        // La garde du camp ne regarde pas le sujet du marché : deux équipes
        // valent deux joueurs, on n'en soutient qu'une (MVP-10b).
        $this->expectException(BetRefused::class);
        $this->expectExceptionMessage('Tu as déjà misé sur Équipe Alice. Retire ta mise pour changer de camp.');

        $this->bets('Sonia', 'Équipe Zoé', 10);
    }

    #[TestDox('La page du marché grise les tuiles du membre avant qu\'il essaie')]
    public function testTheMarketPageGreysTheMemberTilesBeforeTheyTry(): void
    {
        $this->signsIn('Malo');

        $this->client->request('GET', $this->url());

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.board-holder--mine');
    }

    #[TestDox('Et elle parle du match de son équipe, pas de son duel')]
    public function testAndItTalksAboutTheirTeamMatchNotTheirDuel(): void
    {
        $this->signsIn('Malo');

        $this->client->request('GET', $this->url());

        // « Ton propre duel » sur le marché d'un match d'équipe, c'est un
        // écran qui parle d'autre chose que ce qu'il montre.
        self::assertSelectorTextContains('.card__note', 'match de ton équipe');
        self::assertSelectorTextNotContains('.card__note', 'duel');
    }

    #[TestDox('Le public voit un ticket de mise, et son plafond parle du match')]
    public function testTheCrowdSeesAStakeSlipWhoseCapTalksAboutTheMatch(): void
    {
        $this->signsIn('Sonia');

        $this->client->request('GET', $this->url());

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.board-holder--mine');
        self::assertSelectorTextContains('.slip', 'Plafond restant sur ce match');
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
        self::publishTeamRounds($event, withBets: true);
    }

    /** Poser une mise, et rendre son montant. */
    private function bets(string $nickname, string $camp, int $amount): int
    {
        $bet = self::getContainer()->get(PlaceBet::class)(
            $this->participant($nickname),
            $this->campOf($camp),
            $amount,
        );

        return $bet->getAmount();
    }

    private function campOf(string $label): Outcome
    {
        foreach ($this->market()->getOutcomes() as $outcome) {
            if ($outcome->getLabel() === $label) {
                return $outcome;
            }
        }

        self::fail(\sprintf('Le camp « %s » n\'est pas de ce marché.', $label));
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

    private function url(): string
    {
        return '/e/'.$this->code.'/market/'.$this->market()->getId()->toRfc4122();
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

    private function event(): \App\Module\Core\Entity\Event
    {
        $event = self::getContainer()->get(\App\Module\Core\Repository\EventRepository::class)
            ->findOneBy(['joinCode' => $this->code]);
        self::assertInstanceOf(\App\Module\Core\Entity\Event::class, $event);

        return $event;
    }

    private function participant(string $nickname): Participant
    {
        $participant = self::getContainer()->get(ParticipantRepository::class)
            ->findOneBy(['event' => $this->event(), 'nickname' => $nickname]);
        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }

    /**
     * Reprendre le téléphone de quelqu'un.
     *
     * On repose ses cookies plutôt que de le faire rentrer à nouveau : un
     * pseudo déjà pris est refusé à la porte, et c'est bien le même appareil
     * qu'on veut retrouver.
     */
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
