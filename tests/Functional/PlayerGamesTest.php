<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Service\Wallet;
use App\Module\Core\Entity\Participant;
use App\Module\Games\Domain\Exception\GameRefused;
use App\Module\Games\Domain\GameStatus;
use App\Module\Games\Entity\Game;
use App\Module\Games\Service\ProposeGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;

/**
 * L'onglet Jeux du téléphone, et la proposition qui attend le desk (#191,
 * artboard « Joueur · Jeux »).
 */
final class PlayerGamesTest extends WebTestCase
{
    private KernelBrowser $client;

    private string $code;

    /** @var array<string, array<Cookie>> */
    private array $phones = [];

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
        $this->joins('Olive');
        $this->client->request('GET', '/e/'.$this->code.'/staff');
        $this->client->submitForm('Prendre le desk', ['password' => 'change-moi']);
        $this->phones['Olive'] = $this->client->getCookieJar()->all();
    }

    #[TestDox("L'onglet Jeux montre le catalogue, les cinq contraintes, et la barre y mène")]
    public function testTheGamesTabShowsTheCatalogue(): void
    {
        $this->on('Alice');
        $this->client->request('GET', '/e/'.$this->code.'/games');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#games-catalogue', 'Mölkky');
        self::assertSelectorTextContains('.games__rules', 'score net');
        self::assertSelectorTextContains('.nav__tab--current', 'Jeux');
        self::assertSelectorTextContains('.games__top', 'Proposer un jeu');
    }

    #[TestDox('Proposer un jeu le met en attente du desk, et ferme le bouton')]
    public function testProposingPutsTheGameOnHold(): void
    {
        $this->proposes('Alice', 'Lancer de bottes');

        self::assertSelectorTextContains('#games-mine', 'Ton jeu : Lancer de bottes');
        self::assertSelectorTextContains('#games-mine', 'en attente du desk');
        self::assertSelectorNotExists('.games__propose');
        self::assertSame(GameStatus::Proposed, $this->game('Lancer de bottes')->getStatus());
        self::assertSelectorTextNotContains('#games-catalogue', 'Lancer de bottes');
    }

    #[TestDox('Une seconde proposition est refusée : un joueur n\'amène qu\'un jeu')]
    public function testASecondProposalIsRefused(): void
    {
        $this->proposes('Alice', 'Lancer de bottes');

        // L'écran ne la propose plus…
        self::assertSelectorNotExists('details.games__form');

        // …et le service la refuse à qui la forcerait.
        try {
            self::getContainer()->get(ProposeGame::class)($this->participant('Alice'), $this->draft('Ricochets de bouchon'));
            self::fail('Une seconde proposition est passée.');
        } catch (GameRefused $refusal) {
            self::assertSame('Tu as déjà proposé « Lancer de bottes » : un joueur n\'amène qu\'un jeu.', $refusal->getMessage());
        }
    }

    #[TestDox('Un nom déjà au catalogue est refusé, et la saisie reste')]
    public function testANameAlreadyTakenIsRefused(): void
    {
        $this->on('Alice');
        $this->client->request('GET', '/e/'.$this->code.'/games');
        $this->client->submitForm('Envoyer au desk', $this->draft('Mölkky'));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.games__form .slip__error', 'Mölkky');
        self::assertSelectorExists('details.games__form[open]');
    }

    #[TestDox('Le desk retient la proposition : elle entre au catalogue, le joueur en devient le parrain et touche sa prime')]
    public function testTheDeskRetainsTheProposal(): void
    {
        $this->proposes('Alice', 'Lancer de bottes');
        $before = $this->balance('Alice');

        $this->on('Olive');
        $this->client->request('GET', '/e/'.$this->code.'/desk/games');
        self::assertSelectorTextContains('#desk-proposals', 'Lancer de bottes');
        self::assertSelectorTextContains('#desk-proposals', 'proposé par Alice');
        $this->client->submitForm('Retenir Lancer de bottes');
        $this->client->followRedirect();

        self::assertSelectorNotExists('#desk-proposals');
        $game = $this->game('Lancer de bottes');
        self::assertSame(GameStatus::Approved, $game->getStatus());
        self::assertSame('Alice', $game->getSponsor()?->getNickname());
        self::assertSame($before + 10, $this->balance('Alice'));

        $this->on('Alice');
        $this->client->request('GET', '/e/'.$this->code.'/games');
        self::assertSelectorTextContains('#games-mine', 'retenu');
        self::assertSelectorTextContains('#games-catalogue', 'apporté par Alice');
    }

    #[TestDox('Le desk refuse la proposition : le joueur peut en proposer une autre')]
    public function testTheDeskRejectsTheProposal(): void
    {
        $this->proposes('Alice', 'Lancer de bottes');

        $this->on('Olive');
        $this->client->request('GET', '/e/'.$this->code.'/desk/games');
        $this->client->submitForm('Refuser Lancer de bottes');

        self::assertSame(GameStatus::Rejected, $this->game('Lancer de bottes')->getStatus());

        $this->on('Alice');
        $this->client->request('GET', '/e/'.$this->code.'/games');
        self::assertSelectorTextContains('#games-mine', 'refusé');
        self::assertSelectorExists('.games__propose');

        $this->proposes('Alice', 'Ricochets de bouchon');
        self::assertSelectorTextContains('#games-mine', 'Ricochets de bouchon');
    }

    private function proposes(string $nickname, string $name): void
    {
        $this->on($nickname);
        $this->client->request('GET', '/e/'.$this->code.'/games');
        $this->client->submitForm('Envoyer au desk', $this->draft($name));
        self::assertResponseRedirects('/e/'.$this->code.'/games');
        $this->client->followRedirect();
    }

    /** @return array{name: string, material: string, rules: string, win: string, format: string, duration: string} */
    private function draft(string $name): array
    {
        return [
            'name' => $name,
            'material' => 'deux bottes, une corde',
            'rules' => 'On lance la botte le plus loin possible.',
            'win' => 'La plus longue des trois.',
            'duration' => '6',
            'format' => 'duel',
        ];
    }

    private function game(string $name): Game
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $game = $entityManager->getRepository(Game::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Game::class, $game);

        return $game;
    }

    private function balance(string $nickname): int
    {
        return self::getContainer()->get(Wallet::class)->balance($this->participant($nickname));
    }

    private function participant(string $nickname): Participant
    {
        $participant = self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Participant::class)
            ->findOneBy(['nickname' => $nickname]);
        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }

    private function on(string $nickname): void
    {
        $jar = $this->client->getCookieJar();
        $jar->clear();

        foreach ($this->phones[$nickname] as $cookie) {
            $jar->set($cookie);
        }
    }

    private function joins(string $nickname): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', ['nickname' => $nickname, 'avatar' => 'renard', 'role' => 'player']);
        $this->client->followRedirect();

        $this->phones[$nickname] = $this->client->getCookieJar()->all();
    }
}
