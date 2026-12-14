<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\LedgerEntryRepository;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Games\Domain\GameFormat;
use App\Module\Games\Domain\GameStatus;
use App\Module\Games\Entity\Game;
use App\Module\Games\Repository\GameRepository;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamMember;
use App\Module\Teams\Service\GenerateTeamRound;
use App\Module\Teams\Service\PublishTeamRound;
use App\Tests\Support\Avatars;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * L'onglet « Les jeux » du desk (MVP-23b, #98).
 *
 * Le catalogue se fait avant le lancement, au desk, sans terminal. On regarde
 * ce que le commissaire obtient en appuyant, ce qu'on lui refuse, et ce que le
 * parrain touche au livre de comptes.
 */
final class DeskGamesTest extends WebTestCase
{
    private const string PASSWORD = 'change-moi';

    private const array ROSTER = ['Alice', 'Bob', 'Chloé'];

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

        foreach (self::ROSTER as $nickname) {
            $this->joins($nickname);
        }

        $this->joins('Olive');
        $this->takesTheDesk();
    }

    #[TestDox("Un joueur sans le mot de passe n'atteint pas les jeux")]
    public function testAPlayerWithoutThePasswordDoesNotReachTheGames(): void
    {
        $this->joins('Curieuse');

        $this->client->request('GET', $this->games());

        self::assertResponseRedirects('/e/'.$this->code.'/staff');
    }

    #[TestDox('La page liste le catalogue de la partie')]
    public function testThePageListsTheCatalogueOfTheEvent(): void
    {
        $this->client->request('GET', $this->games());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Mölkky');
        self::assertSelectorExists('button:contains("Ajouter au catalogue")');
    }

    #[TestDox('Le catalogue se range en deux sections, « Duel 1v1 » et « Duel équipes », chacune avec ses jeux')]
    public function testTheCatalogueIsSortedIntoTwoSections(): void
    {
        $crawler = $this->client->request('GET', $this->games());

        self::assertResponseIsSuccessful();

        $sections = $crawler->filter('section[data-part]');
        self::assertSame(['Duel 1v1', 'Duel équipes'], $sections->each(
            static fn (Crawler $section): string => \trim($section->filter('h2')->text()),
        ));

        $duels = $sections->eq(0)->filter('.row__nickname')->each(static fn (Crawler $name): string => $name->text());
        $teams = $sections->eq(1)->filter('.row__nickname')->each(static fn (Crawler $name): string => $name->text());

        self::assertCount(8, $duels);
        self::assertContains('Mölkky', $duels);
        self::assertContains('Puissance 4 géant', $duels);
        self::assertCount(6, $teams);
        self::assertContains('Mölkky en équipe', $teams);
        self::assertNotContains('Mölkky', $teams);

        // Avant le lancement, le formulaire propose les deux formats, et eux
        // seuls (#149).
        self::assertSame(
            ['Duel 1v1', 'Duel équipes'],
            $crawler->filter('select[name="format"] option')->each(static fn (Crawler $option): string => \trim($option->text())),
        );
    }

    #[TestDox('Au desk, un jeu d\'équipe s\'ajoute aux points et sans paris, et sa ligne le dit')]
    public function testAtTheDeskATeamGameIsAddedWithPointsAndWithoutBets(): void
    {
        $this->adds(['name' => 'Pong-œuf', 'format' => 'team', 'scoring' => 'points', 'betting' => 'no']);
        $this->client->followRedirect();

        self::assertSelectorTextContains('.row:contains("Pong-œuf")', 'Points · sans paris');
    }

    #[TestDox('Une section sans jeu le dit, plutôt qu\'un bloc vide')]
    public function testASectionWithoutAGameSaysSo(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->getConnection()->executeStatement("UPDATE game_game SET status = 'retired' WHERE format = 'team'");
        $entityManager->clear();

        $crawler = $this->client->request('GET', $this->games());

        self::assertStringContainsString('Aucun jeu « Duel équipes » au catalogue.', $crawler->filter('section[data-part="team"]')->text());
    }

    #[TestDox('Une fois la partie lancée, la page ne propose plus d\'ajouter')]
    public function testOnceTheEventIsRunningThePageNoLongerOffersToAdd(): void
    {
        $this->starts();

        $this->client->request('GET', $this->games());

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('button:contains("Ajouter au catalogue")');
        self::assertSelectorTextContains('body', 'La partie est lancée');
        // Le catalogue reste lisible : c'est ce qu'on va jouer.
        self::assertSelectorTextContains('body', 'Mölkky');
    }

    #[TestDox('Les compteurs disent combien de tours le catalogue permet, et leur longueur')]
    public function testTheCountersSayHowManyRoundsTheCatalogueAllowsAndHowLongTheyAre(): void
    {
        // Un spectateur de plus : il parie et vote, mais ne joue pas. Il ne
        // change donc pas le nombre de duels qu'un tour enchaîne.
        $this->joins('Suzanne', 'spectator');
        $this->takesTheDesk();

        $this->client->request('GET', $this->games());

        // Le catalogue de l'Olympiade : 8 jeux, dont 6 `both` et 2 `duel`, tous
        // jouables en duel. Un jeu donne un tour, donc huit tours : le catalogue
        // borne les jeux, et donc les tours (#133).
        self::assertSelectorTextContains('.desk-stat', '8 jeux en duel, donc 8 tours');
        // Trois joueurs plus Olive font quatre, donc deux duels par tour. Les
        // quatre joueurs, pas les cinq participants : c'est le même effectif
        // des deux côtés de la phrase, sinon elle ne se referme pas.
        self::assertSelectorTextContains('.desk-stat', '2 duels par tour à 4 joueurs');
        // Effectif pair : personne n'a de joker, la phrase n'en parle pas.
        self::assertSelectorTextNotContains('.desk-stat', 'joker');
    }

    #[TestDox('À effectif impair, les compteurs comptent le duel joker avec les autres')]
    public function testWithAnOddFieldTheCountersCountTheJokerDuelWithTheOthers(): void
    {
        // Un cinquième joueur : le cercle laisse une place vide, et elle est
        // **pourvue** (#135). Le tour porte donc trois duels, pas deux plus un
        // à part — et le troisième se joue, se parie et compte comme les autres.
        // Le nombre de tours, lui, ne bouge pas : il vient du catalogue (#133).
        $this->joins('Suzanne');
        $this->takesTheDesk();

        $this->client->request('GET', $this->games());

        self::assertSelectorTextContains('.desk-stat', '8 jeux en duel, donc 8 tours');
        self::assertSelectorTextContains('.desk-stat', '3 duels par tour, dont un duel joker, à 5 joueurs');
    }

    #[TestDox('Le desk des tours mène aux jeux')]
    public function testTheRoundsDeskLeadsToTheGames(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/desk');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="'.$this->games().'"]');
    }

    #[TestDox("L'ajout sans parrain met le jeu au catalogue, sans rien écrire au livre")]
    public function testAddingWithoutASponsorPutsTheGameInTheCatalogueWithoutTouchingTheLedger(): void
    {
        $this->adds(['name' => 'Ricochets de bouchon']);

        self::assertResponseRedirects($this->games());

        $game = $this->game('Ricochets de bouchon');
        self::assertSame(GameStatus::Approved, $game->getStatus());
        self::assertNull($game->getSponsor());
        self::assertSame(GameFormat::Duel, $game->getFormat());
        self::assertSame(6, $game->getLegDurationMin());
        self::assertSame(0, $this->ledgerEntries());
    }

    #[TestDox("L'ajout avec parrain le crédite de 10 jetons, une seule fois")]
    public function testAddingWithASponsorCreditsTenTokensOnlyOnce(): void
    {
        $this->adds(['name' => 'Ricochets de bouchon', 'sponsor' => $this->participant('Chloé')->getId()->toRfc4122()]);

        self::assertResponseRedirects($this->games());
        self::assertSame('Chloé', $this->game('Ricochets de bouchon')->getSponsor()?->getNickname());
        self::assertSame(10, $this->rewardOf('Chloé'));

        // Resoumettre le même nom est refusé, et rien ne s'ajoute au livre.
        $this->adds(['name' => 'Ricochets de bouchon', 'sponsor' => $this->participant('Chloé')->getId()->toRfc4122()]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('.field__error .icon--lock');
        self::assertSelectorTextContains('.field__error', 'est déjà au catalogue');
        self::assertSame(10, $this->rewardOf('Chloé'));
    }

    #[TestDox("Un joueur n'amène qu'un jeu : le second lui est refusé, et son nom est grisé dans la liste des parrains")]
    public function testAPlayerBringsOneGameOnly(): void
    {
        $chloe = $this->participant('Chloé')->getId()->toRfc4122();
        $this->adds(['name' => 'Ricochets de bouchon', 'sponsor' => $chloe]);

        $crawler = $this->client->request('GET', $this->games());

        // La liste du formulaire d'ajout : chaque jeu sans parrain porte
        // aussi la sienne depuis #231.
        $add = 'form[action$="/desk/games/add"] select[name="sponsor"]';
        self::assertCount(1, $crawler->filter(\sprintf('%s option[value="%s"][disabled]', $add, $chloe)));
        self::assertStringContainsString('apporte déjà « Ricochets de bouchon »', $crawler->filter(\sprintf('%s option[value="%s"]', $add, $chloe))->text());

        // La liste grisée ne se soumet pas : on poste comme le ferait un
        // formulaire contourné, et le serveur refuse quand même.
        $this->client->request('POST', $this->games().'/add', [
            '_csrf_token' => $crawler->filter('form[action$="/desk/games/add"] input[name="_csrf_token"]')->attr('value'),
            'name' => 'Palet sur table',
            'sponsor' => $chloe,
            'material' => 'Des palets.',
            'rules' => 'Chacun lance trois palets.',
            'win' => 'Le plus près du maître.',
            'format' => 'team',
            'duration' => '6',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'Chloé apporte déjà « Ricochets de bouchon »');
        self::assertSame(10, $this->rewardOf('Chloé'));
    }

    #[TestDox('Retirer son jeu libère la place : le parrain peut en apporter un autre, mais plus remettre le premier')]
    public function testRetiringTheGameFreesTheSpotButTheFirstCannotComeBackBesideTheSecond(): void
    {
        $chloe = $this->participant('Chloé')->getId()->toRfc4122();
        $this->adds(['name' => 'Ricochets de bouchon', 'sponsor' => $chloe]);
        $this->retires('Ricochets de bouchon');

        $this->adds(['name' => 'Palet sur table', 'sponsor' => $chloe]);

        self::assertResponseRedirects($this->games());

        $this->restores('Ricochets de bouchon');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'Chloé apporte déjà « Palet sur table »');
        self::assertSame(GameStatus::Retired, $this->game('Ricochets de bouchon')->getStatus());
    }

    #[TestDox("Un jeu déjà au catalogue sans parrain s'associe à un joueur, qui touche sa prime une seule fois")]
    public function testAGameAlreadyInTheCatalogueWithoutASponsorIsGivenToAPlayerPaidOnce(): void
    {
        $this->adds(['name' => 'Ricochets de bouchon']);
        self::assertSame(0, $this->ledgerEntries());

        $this->associates('Ricochets de bouchon', 'Chloé');

        self::assertResponseRedirects($this->games());
        self::assertSame('Chloé', $this->game('Ricochets de bouchon')->getSponsor()?->getNickname());
        self::assertSame(10, $this->rewardOf('Chloé'));

        // Le jeu a son parrain : la ligne le nomme et n'offre plus le geste.
        $crawler = $this->client->request('GET', $this->games());
        self::assertStringContainsString('parrain Chloé', $crawler->filter('[data-part="duel"]')->text());
        self::assertCount(0, $crawler->filter(\sprintf(
            'form[action$="/desk/games/sponsor"] input[name="game"][value="%s"]',
            $this->game('Ricochets de bouchon')->getId()->toRfc4122(),
        )));
    }

    #[TestDox('Associer un joueur qui apporte déjà un jeu est refusé, et son nom est grisé dans la liste')]
    public function testGivingAGameToAPlayerWhoAlreadyBringsOneIsRefused(): void
    {
        $chloe = $this->participant('Chloé')->getId()->toRfc4122();
        $this->adds(['name' => 'Ricochets de bouchon', 'sponsor' => $chloe]);
        $this->adds(['name' => 'Palet sur table']);

        $crawler = $this->client->request('GET', $this->games());
        self::assertGreaterThan(0, $crawler->filter(\sprintf('form[action$="/desk/games/sponsor"] option[value="%s"][disabled]', $chloe))->count());

        $this->client->request('POST', $this->games().'/sponsor', [
            '_csrf_token' => $this->token(),
            'game' => $this->game('Palet sur table')->getId()->toRfc4122(),
            'sponsor' => $chloe,
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'Chloé apporte déjà « Ricochets de bouchon »');
        self::assertNull($this->game('Palet sur table')->getSponsor());
        self::assertSame(10, $this->rewardOf('Chloé'));
    }

    #[TestDox("Un jeu qui a son parrain n'en change pas")]
    public function testAGameThatHasItsSponsorDoesNotChangeIt(): void
    {
        $this->adds(['name' => 'Ricochets de bouchon', 'sponsor' => $this->participant('Chloé')->getId()->toRfc4122()]);

        $this->client->request('GET', $this->games());
        $this->client->request('POST', $this->games().'/sponsor', [
            '_csrf_token' => $this->token(),
            'game' => $this->game('Ricochets de bouchon')->getId()->toRfc4122(),
            'sponsor' => $this->participant('Bob')->getId()->toRfc4122(),
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'a déjà son parrain');
        self::assertSame('Chloé', $this->game('Ricochets de bouchon')->getSponsor()?->getNickname());
        self::assertSame(0, $this->rewardOf('Bob'));
    }

    #[TestDox("Une fois la partie lancée, un jeu de duel ne s'associe plus à personne")]
    public function testOnceTheEventIsRunningADuelGameIsNoLongerGivenToAnyone(): void
    {
        $this->adds(['name' => 'Ricochets de bouchon']);
        $this->client->request('GET', $this->games());
        $token = $this->token();
        $this->starts();

        $crawler = $this->client->request('GET', $this->games());
        self::assertCount(0, $crawler->filter('form[action$="/desk/games/sponsor"]'));

        $this->client->request('POST', $this->games().'/sponsor', [
            '_csrf_token' => $token,
            'game' => $this->game('Ricochets de bouchon')->getId()->toRfc4122(),
            'sponsor' => $this->participant('Chloé')->getId()->toRfc4122(),
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->game('Ricochets de bouchon')->getSponsor());
        self::assertSame(0, $this->ledgerEntries());
    }

    #[TestDox("Un jeu de l'organisateur peut être parrainé par un spectateur")]
    public function testAGameCanBeSponsoredByASpectator(): void
    {
        $this->joins('Suzanne', 'spectator');
        $this->takesTheDesk();

        $this->adds(['name' => 'Palet sur table', 'sponsor' => $this->participant('Suzanne')->getId()->toRfc4122()]);

        self::assertResponseRedirects($this->games());
        self::assertSame(10, $this->rewardOf('Suzanne'));
    }

    #[TestDox('Un champ vide, une durée mal tapée ou un nom trop long sont refusés sans rien créer')]
    public function testAnEmptyFieldAnUnusableDurationOrATooLongNameAreRefused(): void
    {
        $this->adds(['name' => '']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'besoin d\'un nom');

        $this->adds(['name' => \str_repeat('a', 61)]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'tient en 60 caractères');

        $this->adds(['name' => 'Palet breton bis', 'material' => '']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'condition de victoire se remplissent');

        $this->adds(['name' => 'Palet breton bis', 'duration' => 'six']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'au moins 1');

        $this->adds(['name' => 'Palet breton bis', 'duration' => '0']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'au moins 1');

        self::assertNull(self::getContainer()->get(GameRepository::class)
            ->named($this->event(), 'Palet breton bis'));
    }

    #[TestDox('La saisie refusée est rendue au commissaire, pas reprise')]
    public function testTheRefusedDraftIsHandedBackToTheCommissioner(): void
    {
        $this->adds(['name' => 'Palet breton bis', 'duration' => 'six', 'rules' => 'On lance très fort.']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Palet breton bis', $this->client->getCrawler()->filter('input[name="name"]')->attr('value'));
        self::assertSame('On lance très fort.', $this->client->getCrawler()->filter('textarea[name="rules"]')->text());
    }

    #[TestDox('Retirer un jeu le sort du catalogue et laisse la prime au parrain')]
    public function testRetiringAGameTakesItOutOfTheCatalogueAndLeavesTheRewardWithItsSponsor(): void
    {
        $this->adds(['name' => 'Ricochets de bouchon', 'sponsor' => $this->participant('Chloé')->getId()->toRfc4122()]);

        $this->retires('Ricochets de bouchon');

        self::assertResponseRedirects($this->games());
        self::assertSame(GameStatus::Retired, $this->game('Ricochets de bouchon')->getStatus());

        // Sorti du catalogue, donc de l'appariement et de la portée des
        // scrutins, qui lisent tous les deux les seuls jeux retenus.
        self::assertNotContains(
            'Ricochets de bouchon',
            \array_map(
                static fn (Game $game): string => $game->getName(),
                self::getContainer()->get(GameRepository::class)->catalogue($this->event()),
            ),
        );

        // Le livre est append-only : la prime versée ne se reprend pas.
        self::assertSame(10, $this->rewardOf('Chloé'));
    }

    #[TestDox('Le nom d\'un jeu retiré renvoie vers la liste des retirés, pas vers un mur')]
    public function testTheNameOfARetiredGamePointsBackAtTheRetiredList(): void
    {
        $this->adds(['name' => 'Ricochets de bouchon']);
        $this->retires('Ricochets de bouchon');

        $this->adds(['name' => 'Ricochets de bouchon']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'a été retiré');
        self::assertSelectorTextContains('.field__error', 'Remets-le au catalogue');
    }

    #[TestDox('Remettre un jeu retiré le rend au catalogue sans repayer son parrain')]
    public function testRestoringARetiredGameReturnsItToTheCatalogueWithoutPayingItsSponsorTwice(): void
    {
        $this->adds(['name' => 'Ricochets de bouchon', 'sponsor' => $this->participant('Chloé')->getId()->toRfc4122()]);
        $this->retires('Ricochets de bouchon');

        $this->restores('Ricochets de bouchon');

        self::assertResponseRedirects($this->games());

        $game = $this->game('Ricochets de bouchon');
        self::assertSame(GameStatus::Approved, $game->getStatus());
        // Le parrain lui revient : `approve()` recopie le proposeur, qui n'a
        // jamais bougé.
        self::assertSame('Chloé', $game->getSponsor()?->getNickname());

        // La clé d'idempotence porte l'identifiant du jeu, et la ligne n'a
        // jamais disparu : l'annonce repart, la prime ne double pas.
        self::assertSame(10, $this->rewardOf('Chloé'));
        self::assertSame(1, $this->ledgerEntries());
    }

    #[TestDox('Une fois la partie lancée, on ne retire plus et on ne remet plus')]
    public function testOnceTheEventIsRunningNothingIsRetiredOrRestored(): void
    {
        $this->adds(['name' => 'Ricochets de bouchon']);
        $this->retires('Ricochets de bouchon');

        // Le jeton est pris avant le lancement : une fois la partie lancée, la
        // page ne montre plus ni « Retirer » ni « Remettre », et c'est bien ce
        // qu'on veut. Reste à vérifier que la règle tient aussi quand l'envoi
        // arrive quand même — d'un onglet resté ouvert, par exemple.
        $this->client->request('GET', $this->games());
        $token = $this->token();
        $molkky = $this->game('Mölkky')->getId()->toRfc4122();
        $retired = $this->game('Ricochets de bouchon')->getId()->toRfc4122();

        $this->starts();

        $this->client->request('POST', $this->games().'/retire', ['_csrf_token' => $token, 'game' => $molkky]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'La partie est lancée');
        self::assertSame(GameStatus::Approved, $this->game('Mölkky')->getStatus());

        $this->client->request('POST', $this->games().'/restore', ['_csrf_token' => $token, 'game' => $retired]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'La partie est lancée');
        self::assertSame(GameStatus::Retired, $this->game('Ricochets de bouchon')->getStatus());
    }

    #[TestDox("Une fois la partie lancée, l'ajout est refusé même en postant le formulaire")]
    public function testOnceTheEventIsRunningAddingIsRefusedEvenByPostingTheForm(): void
    {
        $this->client->request('GET', $this->games());
        $this->starts();

        $this->client->request('POST', $this->games().'/add', [
            '_csrf_token' => $this->token(),
            'name' => 'Ricochets de bouchon',
            'material' => 'Des bouchons.',
            'rules' => 'On lance.',
            'win' => 'Le plus près.',
            'format' => 'duel',
            'duration' => '6',
            'sponsor' => '',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'La partie est lancée');
        self::assertNull(self::getContainer()->get(GameRepository::class)
            ->named($this->event(), 'Ricochets de bouchon'));
    }

    #[TestDox("Le dimanche, avant le premier tour d'équipes, la page propose d'ajouter un jeu d'équipe, et lui seul")]
    public function testOnSundayBeforeTheFirstTeamRoundThePageOffersToAddATeamGameOnly(): void
    {
        $this->opensSunday();

        $crawler = $this->client->request('GET', $this->games());

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('button:contains("Ajouter au catalogue")');
        // Le catalogue des duels est figé depuis le lancement : le formulaire
        // n'offre que le format qui peut encore entrer.
        self::assertSame(
            ['Duel équipes'],
            $crawler->filter('select[name="format"] option')->each(static fn (Crawler $option): string => \trim($option->text())),
        );
        self::assertSelectorTextContains('.header__meta', 'Un jeu d\'équipe s\'ajoute encore, jusqu\'au premier tour d\'équipes publié.');
    }

    #[TestDox("Le dimanche, un jeu d'équipe ajouté au desk entre au catalogue et se retire ; un jeu « les deux » ne se retire pas")]
    public function testOnSundayATeamGameAddedAtTheDeskEntersTheCatalogueAndCanBeRetired(): void
    {
        $this->opensSunday();

        $this->adds(['name' => 'Tir à la corde', 'format' => 'team', 'sponsor' => $this->participant('Chloé')->getId()->toRfc4122()]);

        self::assertResponseRedirects($this->games());
        self::assertSame(GameFormat::Team, $this->game('Tir à la corde')->getFormat());
        self::assertSame(10, $this->rewardOf('Chloé'));

        $this->client->request('GET', $this->games());

        // Le dimanche, seuls les jeux d'équipe se retirent : celui qu'on vient
        // d'ajouter, et les jumeaux des fixtures (#149). Un jeu 1v1 est figé.
        self::assertSelectorExists('button:contains("Retirer Tir à la corde")');
        self::assertSelectorExists('button:contains("Retirer Mölkky en équipe")');
        self::assertSelectorNotExists('button:contains("Retirer Puissance 4 géant")');

        $this->retires('Tir à la corde');

        self::assertSame(GameStatus::Retired, $this->game('Tir à la corde')->getStatus());
    }

    #[TestDox("Une fois un tour d'équipes publié, la page redevient une liste")]
    public function testOnceATeamRoundIsPublishedThePageIsAListAgain(): void
    {
        $this->opensSunday();
        $this->publishesATeamRound();

        $this->client->request('GET', $this->games());

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('button:contains("Ajouter au catalogue")');
        self::assertSelectorNotExists('button:contains("Retirer")');
        self::assertSelectorTextContains('body', 'Un tour d\'équipes est publié : le catalogue ne bouge plus.');
    }

    /** Le programme jusqu'au dimanche matin : duels, vote, draft, matchs. */
    private function opensSunday(): void
    {
        $event = $this->event();
        $phases = self::getContainer()->get(ChangePhase::class);
        $phases->start($event);

        while (PhaseKind::TeamMatches !== $event->getActivePhase()?->getKind()) {
            $phases->next($event);
        }
    }

    /** Deux équipes, capitaines seuls, et leur premier tour publié. */
    private function publishesATeamRound(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $event = $this->event();

        foreach (['Alice', 'Bob'] as $seed => $nickname) {
            $captain = $this->participant($nickname);
            $team = new Team($event, $captain, $seed + 1);
            $entityManager->persist($team);
            $entityManager->persist(new TeamMember($team, $captain));
        }

        $entityManager->flush();

        self::getContainer()->get(PublishTeamRound::class)(
            $event,
            self::getContainer()->get(GenerateTeamRound::class)($event),
        );
    }

    /**
     * Le geste du commissaire : remplir le formulaire et appuyer. Les champs
     * non cités prennent une valeur qui passe, pour que chaque test ne parle
     * que de ce qu'il vérifie.
     *
     * @param array<string, string> $fields
     */
    private function adds(array $fields): void
    {
        $this->client->request('GET', $this->games());
        $this->client->submitForm('Ajouter au catalogue', $fields + [
            'name' => 'Ricochets de bouchon',
            'material' => 'Des bouchons et une planche.',
            'rules' => 'Chacun lance trois bouchons.',
            'win' => 'Le plus près du bord.',
            'format' => 'duel',
            'duration' => '6',
            'sponsor' => '',
        ]);
    }

    /** Le geste « Associer » de la ligne de ce jeu, pour ce joueur. */
    private function associates(string $name, string $nickname): void
    {
        $this->client->request('GET', $this->games());
        $this->client->submitForm('Associer '.$name, ['sponsor' => $this->participant($nickname)->getId()->toRfc4122()]);
    }

    /** Le bouton « Retirer » de la ligne de ce jeu. */
    private function retires(string $name): void
    {
        $this->client->request('GET', $this->games());
        $this->client->submitForm('Retirer '.$name);
    }

    private function restores(string $name): void
    {
        $this->client->request('GET', $this->games());
        $this->client->submitForm('Remettre '.$name);
    }

    /**
     * Le jeton de la page, pour les envois que le navigateur de test ne peut
     * pas faire — poster un formulaire que la page ne montre plus.
     */
    private function token(): string
    {
        return $this->client->getCrawler()->filter('input[name="_csrf_token"]')->first()->attr('value') ?? '';
    }

    private function game(string $name): Game
    {
        $game = self::getContainer()->get(GameRepository::class)->named($this->event(), $name);
        self::assertInstanceOf(Game::class, $game);

        return $game;
    }

    /** Ce que ce participant a touché en primes de validation de jeu. */
    private function rewardOf(string $nickname): int
    {
        $paid = 0;

        foreach ($this->approvalEntries() as $entry) {
            if ($entry->getParticipant()?->getNickname() === $nickname) {
                $paid += $entry->getAmount();
            }
        }

        return $paid;
    }

    private function ledgerEntries(): int
    {
        return \count($this->approvalEntries());
    }

    /** @return list<LedgerEntry> */
    private function approvalEntries(): array
    {
        /** @var list<LedgerEntry> $entries */
        $entries = self::getContainer()->get(LedgerEntryRepository::class)
            ->findBy(['kind' => LedgerKind::GameApproved]);

        return $entries;
    }

    /** Lance la partie : la première phase du programme devient active. */
    private function starts(): void
    {
        self::getContainer()->get(ChangePhase::class)->start($this->event());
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

    private function games(): string
    {
        return '/e/'.$this->code.'/desk/games';
    }

    private function takesTheDesk(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/staff');
        $this->client->submitForm('Entrer comme commissaire', ['password' => self::PASSWORD]);
        $this->client->followRedirect();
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
    }
}
