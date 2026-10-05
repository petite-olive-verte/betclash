<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\MasterView;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Games\Domain\GameFormat;
use App\Module\Games\Entity\Game;
use App\Module\Games\Repository\GameRepository;
use App\Module\Games\Service\CastVote;
use App\Tests\Support\Avatars;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Le vote du meilleur jeu au mur, le dimanche soir juste avant la remise des
 * prix (décision de l'organisateur du 30 septembre 2026).
 *
 * Le mur passe tout seul sur le vote quand la phase s'ouvre, montre les jeux en
 * lice et combien ont voté — jamais qui mène —, puis le jeu élu à la clôture.
 * Le téléphone, lui, retrouve le jeu élu sur sa page de vote.
 */
final class BestGameWallTest extends WebTestCase
{
    use StartsTheGame;

    private const string TOKEN = 'jeton-de-l-ecran-maitre';

    private const string GIFT = 'Ricochets de bouchon';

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

        $this->joins('Alice');
        $this->joins('Bob');
        $this->joins('Chloé');
        $this->sponsors('Chloé', self::GIFT);
    }

    #[TestDox('Le vote s\'ouvre : le mur passe sur les jeux en lice, 1v1 et équipe ensemble, et personne n\'a encore voté')]
    public function testTheOpeningBallotTakesTheWallWithEveryGameUpForVote(): void
    {
        $this->reachesTheVote();

        self::assertSame(MasterView::Vote, $this->event()->getMasterView());

        $wall = $this->wall()->filter('main')->text();

        self::assertStringContainsString('Votez', $wall);
        self::assertStringContainsString(self::GIFT, $wall);
        self::assertStringContainsString('apporté par Chloé', $wall);
        self::assertStringContainsString('Puissance 4 géant', $wall);
        self::assertStringContainsString('Mölkky en équipe', $wall);
        self::assertStringContainsString('0 bulletin déposé', $wall);
    }

    #[TestDox('Un bulletin déposé fait avancer le compteur, sans dire qui mène')]
    public function testACastBallotCountsWithoutTellingWhoLeads(): void
    {
        $this->reachesTheVote();
        $this->votes('Alice', [self::GIFT]);

        $wall = $this->wall()->filter('main')->text();

        self::assertStringContainsString('1 bulletin déposé', $wall);
        self::assertStringNotContainsString('Meilleur jeu du week-end', $wall);
    }

    #[TestDox('La clôture laisse au mur le jeu élu et son parrain, et le téléphone le retrouve sur sa page de vote')]
    public function testTheClosingLeavesTheElectedGameOnTheWallAndOnThePhone(): void
    {
        $this->reachesTheVote();
        $this->votes('Alice', [self::GIFT]);
        $this->votes('Bob', [self::GIFT, 'Mölkky']);

        $this->next();

        $wall = $this->wall()->filter('main')->text();

        self::assertStringContainsString('Meilleur jeu du week-end', $wall);
        self::assertStringContainsString(self::GIFT, $wall);
        self::assertStringContainsString('Apporté par Chloé', $wall);
        self::assertStringContainsString('6 points de vote', $wall);

        // Le téléphone de Chloé, la dernière entrée : sa session est restée
        // dans le bocal.
        $this->client->request('GET', '/e/'.$this->code.'/vote');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#vote-result', self::GIFT);
    }

    #[TestDox('Un vote auquel personne n\'a pris part ne décerne rien')]
    public function testABallotNobodyCastAwardsNothing(): void
    {
        $this->reachesTheVote();
        $this->next();

        self::assertStringContainsString('Non décerné', $this->wall()->filter('main')->text());
    }

    private function reachesTheVote(): void
    {
        self::startTheGame($this->event());

        while (PhaseKind::Vote !== $this->event()->getActivePhase()?->getKind()) {
            $this->next();
        }
    }

    private function next(): void
    {
        self::getContainer()->get(ChangePhase::class)->next($this->event());
    }

    /**
     * @param list<string> $names
     */
    private function votes(string $nickname, array $names): void
    {
        $phase = $this->event()->getActivePhase();
        self::assertInstanceOf(Phase::class, $phase);

        $games = self::getContainer()->get(GameRepository::class)->findBy(['event' => $this->event()]);

        self::getContainer()->get(CastVote::class)(
            $phase,
            $this->participant($nickname),
            \array_map(static function (string $name) use ($games): string {
                foreach ($games as $game) {
                    if ($game->getName() === $name) {
                        return $game->getId()->toRfc4122();
                    }
                }

                self::fail(\sprintf('Le jeu « %s » n\'est pas au catalogue.', $name));
            }, $names),
        );
    }

    /** Un jeu apporté par un participant, et retenu : il en est le parrain. */
    private function sponsors(string $nickname, string $name): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $game = new Game(
            $this->event(),
            $name,
            'Un bouchon, un seau.',
            'Trois lancers chacun.',
            'Le plus de ricochets.',
            GameFormat::Duel,
            5,
            $this->participant($nickname),
        );
        $game->approve();
        $entityManager->persist($game);
        $entityManager->flush();
    }

    private function wall(): Crawler
    {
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
        $participant = self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Participant::class)
            ->findOneBy(['nicknameKey' => Nickname::fromString($nickname)->key]);

        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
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

        self::assertResponseIsSuccessful();
    }
}
