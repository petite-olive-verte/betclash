<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Service\ChangePhase;
use App\Module\Games\Domain\GameFormat;
use App\Module\Games\Entity\Game;
use App\Module\Games\Repository\GameRepository;
use App\Module\Games\Repository\VoteRepository;
use App\Tests\Support\Avatars;
use App\Tests\Support\SpyHub;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;

/**
 * L'écran de vote du téléphone (MVP-23, artboard « Joueur · Vote »).
 *
 * Trois emplacements — 3, 2, 1 — qu'on remplit depuis le catalogue du
 * scrutin, et qu'on peut refaire tant que la phase dure. Le glisser-déposer
 * de l'artboard devient trois listes déroulantes : doc/13-tickets.md §1 coupe
 * les Live Components au profit des formulaires classiques.
 */
final class VotePageTest extends WebTestCase
{
    private KernelBrowser $client;

    private string $code;

    private Event $event;

    /** @var array<string, array<Cookie>> */
    private array $phones = [];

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

        $this->event = self::getContainer()->get(OlympiadeFixtures::class)->load();
        $this->code = $this->event->getJoinCode()->value;

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();
    }

    #[TestDox("Sans session, la page renvoie vers l'entrée par code")]
    public function testWithoutASessionThePageSendsBackToTheCodeEntry(): void
    {
        $this->client->request('GET', $this->url());

        self::assertResponseRedirects('/j/'.$this->code);
    }

    #[TestDox('Hors scrutin, la page le dit plutôt que de montrer un formulaire mort')]
    public function testOutsideABallotThePageSaysSo(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');

        $this->opens('Alice');

        self::assertSelectorTextContains('main', 'Aucun scrutin');
        self::assertSelectorNotExists('#vote-form');
    }

    #[TestDox("L'onglet « Vote » n'apparaît dans la barre que pendant le scrutin")]
    public function testTheVoteTabOnlyAppearsInTheBarDuringTheBallot(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');

        $this->opens('Alice', '/e/'.$this->code.'/rankings');
        self::assertSelectorTextNotContains('.nav', 'Vote');

        $this->reachesTheVotePhase();

        $this->opens('Alice', '/e/'.$this->code.'/rankings');
        self::assertSelectorTextContains('.nav', 'Vote');
    }

    #[TestDox('Pendant le scrutin, les jeux au vote sont proposés')]
    public function testDuringTheBallotTheGamesUpForVoteAreOffered(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->reachesTheVotePhase();

        $this->opens('Alice');

        self::assertSelectorExists('#vote-form');
        self::assertSelectorTextContains('#vote-form', 'Mölkky');
    }

    #[TestDox('Mon jeu ne m\'est pas proposé : on ne vote pas pour le sien')]
    public function testMyOwnGameIsNotOfferedToMe(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->sponsors('Alice', 'Ricochets de bouchon');
        $this->reachesTheVotePhase();

        // Il est au catalogue, grisé « pas le tien » (#190), et dans aucune
        // liste : il ne se choisit pas.
        $this->opens('Alice');
        self::assertSelectorTextNotContains('#vote-form select', 'Ricochets de bouchon');
        self::assertSelectorTextNotContains('#vote-form .vote__game:not(.vote__game--own)', 'Ricochets de bouchon');
        self::assertSelectorTextContains('.vote__game--own', 'Ricochets de bouchon');
        self::assertSelectorTextContains('.vote__game--own', 'pas le tien');

        $this->opens('Bob');
        self::assertSelectorTextContains('#vote-form select', 'Ricochets de bouchon');
        self::assertSelectorNotExists('.vote__game--own');
    }

    #[TestDox('Un bulletin déposé se retrouve rempli au retour sur la page')]
    public function testACastBallotIsFoundFilledInOnComingBackToThePage(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->reachesTheVotePhase();

        $this->opens('Alice');
        $this->casts(['Mölkky', 'Palet breton', 'Curling de table']);

        self::assertResponseRedirects($this->url());
        $this->client->followRedirect();

        self::assertSame($this->gameId('Mölkky'), $this->selected('first'));
        self::assertSame($this->gameId('Palet breton'), $this->selected('second'));
        self::assertSame($this->gameId('Curling de table'), $this->selected('third'));
        // Les cartes 3 · 2 · 1 le disent aussi, dans l'ordre (#190).
        self::assertSelectorTextSame('.vote__card--3 .vote__slot-name', 'Mölkky');
        self::assertSelectorTextSame('.vote__card--2 .vote__slot-name', 'Palet breton');
        self::assertSelectorTextSame('.vote__card--1 .vote__slot-name', 'Curling de table');
    }

    #[TestDox('Un bulletin de deux jeux passe : le troisième emplacement peut rester vide')]
    public function testABallotOfTwoGamesGoesThrough(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->reachesTheVotePhase();

        $this->opens('Alice');
        $this->casts(['Mölkky', 'Palet breton', null]);

        self::assertResponseRedirects($this->url());
        $this->client->followRedirect();

        self::assertSame($this->gameId('Mölkky'), $this->selected('first'));
        self::assertSame('', $this->selected('third'));
    }

    #[TestDox('Le même jeu à deux places est refusé, sans perdre la saisie')]
    public function testTheSameGameInTwoSlotsIsRefused(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->reachesTheVotePhase();

        $this->opens('Alice');
        $this->casts(['Mölkky', 'Mölkky', null]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#vote-form', 'deux places');
        self::assertSame($this->gameId('Mölkky'), $this->selected('first'));
    }

    #[TestDox('Un bulletin vide est refusé')]
    public function testAnEmptyBallotIsRefused(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->reachesTheVotePhase();

        $this->opens('Alice');
        $this->casts([null, null, null]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#vote-form', 'au moins un');
    }

    #[TestDox('Un spectateur vote comme les joueurs')]
    public function testASpectatorVotesLikeThePlayers(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->joins('Chloé', 'spectator');
        $this->reachesTheVotePhase();

        $this->opens('Chloé');
        $this->casts(['Mölkky', null, null]);

        self::assertResponseRedirects($this->url());
        $this->client->followRedirect();

        self::assertSame($this->gameId('Mölkky'), $this->selected('first'));
    }

    #[TestDox('Le scrutin clos entre-temps ne prend pas le bulletin, et le dit')]
    public function testTheBallotClosedInTheMeantimeDoesNotTakeTheVote(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->reachesTheVotePhase();

        $this->opens('Alice');
        $this->closesTheBallot();
        $this->casts(['Mölkky', null, null]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'Aucun scrutin');
        self::assertSelectorNotExists('#vote-form');
        self::assertSame([], self::getContainer()->get(VoteRepository::class)->findAll());
    }

    #[TestDox('Ne remplir que « 1 point » ne donne pas 3 points : le trou est refusé')]
    public function testFillingOnlyTheOnePointSlotDoesNotGiveThreePoints(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->reachesTheVotePhase();

        $this->opens('Alice');
        $this->casts([null, null, 'Mölkky']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#vote-form', 'en partant du haut');
        self::assertSame([], self::getContainer()->get(VoteRepository::class)->findAll());
    }

    #[TestDox('Voter pour son propre jeu est refusé, et le message le nomme')]
    public function testVotingForOnesOwnGameIsRefusedAndTheMessageNamesIt(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->sponsors('Alice', 'Ricochets de bouchon');
        $this->reachesTheVotePhase();

        // Le jeu n'est pas dans ma liste : c'est un bulletin forgé, celui du
        // pote malin qui recopie l'identifiant d'un autre écran
        // (doc/10-securite.md §1).
        $this->opens('Alice');
        $this->client->request('POST', $this->url(), [
            '_csrf_token' => $this->csrfToken(),
            'first' => $this->gameId('Ricochets de bouchon'),
            'second' => '',
            'third' => '',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#vote-form', 'Ricochets de bouchon');
        self::assertSelectorTextContains('#vote-form', 'on ne vote pas pour le sien');
    }

    #[TestDox('Échanger ses deux premiers jeux passe : le bulletin se réécrit entier')]
    public function testSwappingOnesFirstTwoGamesGoesThrough(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->reachesTheVotePhase();

        $this->opens('Alice');
        $this->casts(['Mölkky', 'Palet breton', 'Curling de table']);
        $this->client->followRedirect();

        // Les deux index uniques du bulletin — un rang une fois, un jeu une
        // fois — refuseraient un échange en place.
        $this->casts(['Palet breton', 'Mölkky', 'Curling de table']);

        self::assertResponseRedirects($this->url());
        $this->client->followRedirect();

        self::assertSame($this->gameId('Palet breton'), $this->selected('first'));
        self::assertSame($this->gameId('Mölkky'), $this->selected('second'));
        self::assertSame($this->gameId('Curling de table'), $this->selected('third'));
    }

    private function csrfToken(): string
    {
        $field = $this->client->getCrawler()->filter('#vote-form input[name="_csrf_token"]');
        self::assertCount(1, $field);

        return $field->attr('value') ?? '';
    }

    private function closesTheBallot(): void
    {
        self::getContainer()->get(ChangePhase::class)->next($this->freshEvent());
    }

    /**
     * @param list<string|null> $names les trois emplacements, du 3 au 1
     */
    private function casts(array $names): void
    {
        $this->client->submitForm('Enregistrer mon vote', [
            'first' => null === $names[0] ? '' : $this->gameId($names[0]),
            'second' => null === $names[1] ? '' : $this->gameId($names[1]),
            'third' => null === $names[2] ? '' : $this->gameId($names[2]),
        ]);
    }

    private function selected(string $slot): string
    {
        $option = $this->client->getCrawler()->filter(\sprintf('#vote-form select[name="%s"] option[selected]', $slot));

        return 1 === $option->count() ? $option->attr('value') ?? '' : '';
    }

    private function gameId(string $name): string
    {
        foreach (self::getContainer()->get(GameRepository::class)->findBy(['event' => $this->event->getId()]) as $game) {
            if ($game->getName() === $name) {
                return $game->getId()->toRfc4122();
            }
        }

        self::fail(\sprintf('Le jeu « %s » n\'est pas au catalogue.', $name));
    }

    private function sponsors(string $nickname, string $name): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $participant = $entityManager->getRepository(Participant::class)
            ->findOneBy(['nicknameKey' => Nickname::fromString($nickname)->key]);
        self::assertInstanceOf(Participant::class, $participant);

        $game = new Game(
            $this->freshEvent(),
            $name,
            'Un bouchon, un seau.',
            'Trois lancers chacun.',
            'Le plus de ricochets.',
            GameFormat::Duel,
            5,
            $participant,
        );
        $game->approve();
        $entityManager->persist($game);
        $entityManager->flush();
    }

    private function reachesTheVotePhase(): void
    {
        // Les joueurs sont entrés par le formulaire, donc dans d'autres
        // requêtes : l'évènement se relit avant qu'on fasse avancer le
        // programme.
        $event = $this->freshEvent();
        $phases = self::getContainer()->get(ChangePhase::class);

        if (EventStatus::Running !== $event->getStatus()) {
            $phases->start($event);
        }

        while (PhaseKind::Vote !== $event->getActivePhase()?->getKind()) {
            $phases->next($event);
        }
    }

    private function freshEvent(): Event
    {
        $event = self::getContainer()->get(EntityManagerInterface::class)->find(Event::class, $this->event->getId());
        self::assertInstanceOf(Event::class, $event);

        return $event;
    }

    private function url(): string
    {
        return '/e/'.$this->code.'/vote';
    }

    private function opens(string $nickname, ?string $url = null): void
    {
        $jar = $this->client->getCookieJar();
        $jar->clear();

        foreach ($this->phones[$nickname] as $cookie) {
            $jar->set($cookie);
        }

        $this->client->request('GET', $url ?? $this->url());

        self::assertResponseIsSuccessful();
    }

    private function joins(string $nickname, string $role = 'player'): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'nickname' => $nickname,
            'avatar' => Avatars::next(),
            'role' => $role,
        ]);
        $this->client->followRedirect();

        self::assertResponseIsSuccessful();

        $this->phones[$nickname] = $this->client->getCookieJar()->all();
    }
}
