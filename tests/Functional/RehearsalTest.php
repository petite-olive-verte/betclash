<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Contract\BalanceReaderInterface;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\MasterView;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\EventRepository;
use App\Shared\Config\BetclashConfig;
use App\Shared\Realtime\Topic;
use App\Tests\Support\Avatars;
use App\Tests\Support\SpyHub;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\DomCrawler\Link;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Uid\Uuid;

/**
 * La répétition générale (MVP-27, #28).
 *
 * Le week-end entier, joué d'un bloc, par HTTP et par lui seul : les formulaires
 * et les liens que la salle touche, jamais un service appelé à la main. C'est ce
 * qui la distingue des cinquante-sept autres fichiers fonctionnels, qui prouvent
 * chacun un écran ; celui-ci prouve qu'on va de l'entrée du premier téléphone à
 * la révélation du dernier titre sans se retrouver coincé.
 *
 * **Cinq téléphones, cinq bocaux à cookies.** Le desk n'en a pas de plus : c'est
 * le téléphone d'un des cinq, promu staff par la page Staff (doc/04 §3.3, « le
 * greffier est un participant à qui on a délégué »). Seul le mur a le sien, avec
 * son jeton signé (doc/04 §3.1).
 *
 * Effectif impair à dessein : le joker est exercé, et il change de joueur d'un
 * jeu au suivant (ADR-025).
 *
 * Ce qui reste hors de portée ici : le direct multi-écrans, qui demande un hub
 * Mercure (doc/09 §5). La répétition à cinq **vrais** téléphones reste à tenir à
 * la main, et le README en porte la check-list.
 */
final class RehearsalTest extends WebTestCase
{
    /** Le mot de passe du desk en environnement de test, tapé en clair. */
    private const string PASSWORD = 'change-moi';

    /** Le jeton du mur, celui de `.env.test`. */
    private const string MASTER_TOKEN = 'jeton-de-l-ecran-maitre';

    /** La salle, dans l'ordre où elle entre. */
    private const array ROOM = ['Alice', 'Bob', 'Chloé', 'Diane', 'Ernest'];

    /** Qui tient le desk : un joueur comme les autres, et qui joue aussi. */
    private const string DESK = 'Alice';

    /** Qui apporte un jeu, et touche donc la prime de parrain. */
    private const string SPONSOR = 'Ernest';

    /** Le jeu qu'il apporte, celui que la salle élira le dimanche soir. */
    private const string GIFT = 'Ricochets de bouchon';

    /** Un second jeu, que le desk lui refuse : un joueur n'amène qu'un jeu. */
    private const string TEAM_GIFT = 'Ricochets de bouchon en équipe';

    private KernelBrowser $client;

    private string $code;

    /** @var array<string, array<Cookie>> */
    private array $phones = [];

    /**
     * Le camp que chaque téléphone a misé, par pseudo : c'est lui qui dit si le
     * règlement devait le payer.
     *
     * @var array<string, string>
     */
    private array $backed = [];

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
    }

    #[TestDox('Les cinq téléphones entrent, le desk se prend depuis l\'un d\'eux, et la partie se lance')]
    public function testTheFivePhonesEnterTheDeskIsTakenFromOneOfThemAndTheGameStarts(): void
    {
        $this->everyoneEnters();

        // Chacun arrive avec sa cagnotte, et son propre écran la lui montre :
        // c'est bien cinq téléphones, et non cinq fois le dernier.
        foreach (self::ROOM as $nickname) {
            $this->on($nickname);
            $this->client->request('GET', $this->url());

            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('.wallet', '100', $nickname.' n\'a pas sa cagnotte.');
        }

        // Le mur se remplit pendant qu'ils entrent : cinq arrivées, cinq
        // publications sur le canal du lobby. Ce que le hub porte, pas ce que
        // l'écran repeint — ça, il faut un hub et deux téléphones (doc/09 §5).
        self::assertCount(5, $this->carriedOn(Topic::lobby($this->event()->getId())), 'Le lobby ne suit pas les arrivées.');

        $this->takesTheDesk();

        // Un joueur a apporté un jeu : le desk l'inscrit avant le lancement,
        // et son parrain touche sa prime (ADR-017, `game_approved`). Il n'en
        // amène qu'un : le second lui est refusé, et ne paie rien.
        $this->addsAGame(self::SPONSOR, self::GIFT, 'duel');
        $this->isRefusedASecondGame(self::SPONSOR, self::TEAM_GIFT);

        self::assertSame(110, $this->balanceOf(self::SPONSOR), self::SPONSOR.' n\'a pas touché sa prime de parrain.');

        $crawler = $this->client->request('GET', $this->url('/desk/direction'));

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('La partie n\'est pas lancée', $crawler->filter('.screen')->text());

        $this->client->clickLink('Lancer la partie');
        $this->client->submitForm('Confirmer le lancement');
        $crawler = $this->client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Samedi — duels', $crawler->filter('.screen')->text());

        // La cagnotte de chacun au coup d'envoi : tout ce qui suit s'y mesure.
        $purse = $this->purses();

        $game = $this->publishesARound(1);

        // Cinq joueurs : deux duels ordinaires et un duel joker. Les trois se
        // saisissent depuis #135, donc les trois sont dans la file du greffier,
        // et celui qui tient le joker se lit à côté de son pseudo.
        $crawler = $this->client->request('GET', $this->url('/desk/scoring'));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.header__meta', '3 à saisir');
        self::assertStringContainsString('(joker)', $crawler->filter('.list')->text());

        // Rien n'est encore fini : l'onglet des rencontres finies est vide.
        $crawler = $this->client->request('GET', $this->url('/desk/scoring?tab=done'));

        self::assertStringNotContainsString('(joker)', $crawler->filter('.list')->text());

        // Le tour est annoncé à toute la salle, chacun sur son téléphone, et
        // chacun sait quand il joue et contre qui.
        foreach (self::ROOM as $nickname) {
            $this->on($nickname);
            $crawler = $this->client->request('GET', $this->url('/round'));

            self::assertResponseIsSuccessful();
            self::assertStringContainsString('Tour 1 · ', $crawler->filter('.grid-round__title')->text());
            self::assertCount(3, $crawler->filter('.grid-duel'), $nickname.' ne voit pas les trois lignes du tour.');

            $this->readsHisOwnDuel($nickname);
        }

        // Le commissaire sort du desk par la porte, et non par l'URL : c'est le
        // lien que #125 a posé, monté dans l'en-tête par #257, et il doit
        // rester cliquable — il a son duel à jouer entre deux saisies (récit 26).
        $this->onTheDesk();
        $crawler = $this->client->request('GET', $this->url('/desk'));

        self::assertResponseIsSuccessful();

        $this->client->click($crawler->selectLink('Ma partie')->link());

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#ton-duel');

        // Toute la salle mise, chacun sur un duel où il ne joue pas. Le
        // commissaire y va depuis le même téléphone : tenir le desk ne le sort
        // pas de la partie (#125).
        foreach (self::ROOM as $nickname) {
            $this->bets($nickname, 10);

            self::assertSame($purse[$nickname] - 10, $this->balanceOf($nickname), $nickname.' n\'a pas été débité de sa mise.');
        }

        $winners = $this->scoresEveryDuel();

        // Trois verdicts, et non deux : le duel joker se saisit et se règle
        // comme les autres depuis #135, donc le tour n'a plus de trou.
        self::assertCount(3, $winners, 'Le tour n\'a pas rendu ses trois verdicts.');

        // Chacun relit sa journée sur son téléphone : le duel gagné et ses
        // points, la mise payée ou perdue, et le solde qui en découle.
        foreach (self::ROOM as $nickname) {
            $this->on($nickname);
            $crawler = $this->client->request('GET', $this->url('/me'));

            self::assertResponseIsSuccessful();

            $wonADuel = \in_array($nickname, $winners, true);
            $backedAWinner = \in_array($this->backed[$nickname], $winners, true);

            if ($wonADuel) {
                // Trois manches à zéro : quatre points au barème, et la prime
                // de terrain (`duels.points`, `rewards.duel_won`).
                self::assertStringContainsString('gagné 3–0 · +4 pts', $crawler->filter('#me-duels')->text());
            }

            // Le sort de la mise se lit à son net, comme sur l'artboard
            // « Joueur · Moi » (#187) : « +4 » gagnée, « −10 » perdue.
            self::assertMatchesRegularExpression(
                $backedAWinner ? '/Réglé · .* \+\d+/u' : '/Réglé · .* −\d+/u',
                $crawler->filter('#me-bets')->text(),
                $nickname.' ne lit pas le sort de sa mise.',
            );

            // Un pari gagné rend une somme que le mutuel décide : on vérifie
            // qu'elle est arrivée, pas combien. Le reste est au jeton près.
            if ($backedAWinner) {
                self::assertGreaterThan($purse[$nickname] - 10, $this->balanceOf($nickname), $nickname.' a misé sur le vainqueur sans être payé.');
                continue;
            }

            self::assertSame(
                $purse[$nickname] - ($wonADuel ? 0 : 10),
                $this->balanceOf($nickname),
                $nickname.' a misé sur le perdant : sa mise ne revient pas.',
            );
        }

        // Chacun de ceux qui ont joué a reçu sa rencontre sur son canal privé :
        // le ticket et le solde d'un joueur ne passent pas par un canal que
        // toute la salle écoute (doc/07 §2).
        $joker = $this->jokerOf(1);

        foreach (self::ROOM as $nickname) {
            if ($nickname === $joker) {
                continue;
            }

            self::assertNotSame(
                [],
                $this->carriedOn(Topic::participant($this->event()->getId(), $this->participant($nickname)->getId())),
                $nickname.' n\'a rien reçu sur son canal privé.',
            );
        }

        // Le classement s'ouvre au premier verdict, et il porte tout l'effectif.
        // Celui qui tient le joker ne tire rien du duel qu'il tient, mais son
        // duel à lui compte comme les autres (ADR-027).
        $crawler = $this->client->request('GET', $this->url('/rankings'));

        self::assertResponseIsSuccessful();

        $standings = $this->standingsOf($crawler);

        self::assertCount(5, $standings);

        foreach (self::ROOM as $nickname) {
            self::assertSame(
                \in_array($nickname, $winners, true) ? '4' : '0',
                $standings[$nickname],
                $nickname.' n\'a pas les points de sa journée.',
            );
        }

        // Un téléphone s'éteint : le commissaire lui redonne un lien, et son
        // porteur retrouve sa journée entière.
        $this->recoversAPhone(self::ROOM[1]);

        // Le tour 2 se joue à un **autre** jeu : le tour 1 a consommé le sien
        // (ADR-025). Et le joker change de porteur, la rotation avançant d'un
        // cran — c'est le deuxième critère de nomination (#135).
        self::assertNotSame($game, $this->publishesARound(2), 'Le tour 2 rejoue le jeu du tour 1.');
        self::assertNotSame($this->jokerOf(1), $this->jokerOf(2), 'Le même joueur tient le joker deux tours de suite.');

        self::assertCount(3, $this->scoresEveryDuel());

        // Il est dix-neuf heures : le commissaire publie un tour de plus, la
        // salle mise dessus, et il clôt quand même le samedi. C'est la sortie
        // réelle de la phase (doc/13 §1), et elle rembourse.
        $this->publishesARound(3);

        $before = [];

        foreach (self::ROOM as $nickname) {
            $before[$nickname] = $this->balanceOf($nickname);

            $this->bets($nickname, 10);

            self::assertSame($before[$nickname] - 10, $this->balanceOf($nickname));
        }

        $this->onTheDesk();
        $crawler = $this->client->request('GET', $this->url('/desk/direction'));

        self::assertResponseIsSuccessful();

        // Ce que la clôture emporte, dit avant d'appuyer (doc/03 §2). Trois
        // rencontres, le duel joker compris : il reste en suspens comme un
        // autre, et son marché rembourse comme un autre (#135, récit 20).
        $hint = $crawler->filter('.card__hint')->text();

        self::assertStringContainsString('3 rencontres non jouées', $hint);
        self::assertStringContainsString('3 marchés remboursés', $hint);

        $this->client->clickLink('Passer à la phase suivante');
        $this->client->submitForm('Confirmer le passage');
        $crawler = $this->client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Équipes — draft et matchs', $crawler->filter('.screen')->text());

        // Les mises du tour avorté sont rendues, au jeton près.
        foreach (self::ROOM as $nickname) {
            self::assertSame($before[$nickname], $this->balanceOf($nickname), $nickname.' n\'a pas été remboursé.');
        }

        // Et la grille le dit à la salle, plutôt que de laisser un tour en
        // suspens : les duels du tour 3 sont annulés.
        $this->on(self::ROOM[0]);
        $crawler = $this->client->request('GET', $this->url('/round'));

        self::assertResponseIsSuccessful();
        self::assertCount(3, $crawler->filter('#round-3 .grid-duel--cancelled'));

        // Le draft s'est dit à voix haute : le commissaire saisit les équipes,
        // capitaines proposés depuis le classement, puis répartit le reste.
        $this->composesTheTeams();

        // Dimanche matin : la phase est la même, celle des équipes, et rien
        // ne se pose tout seul. Le commissaire choisit le jeu d'équipe du
        // premier tour, relit l'aperçu et publie, comme le samedi (#148).
        // Deux équipes, donc un match.
        $this->publishesTheFirstTeamRound();
        $crawler = $this->client->request('GET', $this->url('/desk/matches'));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.header__meta', '1 à saisir');

        // Le moment des paris (#294) : le commissaire les ouvre au mur, sur
        // le match qui passe.
        $this->opensTheBetsOfTheNextMatch();

        // Le public mise sur le match qui passe, et les membres des deux camps
        // ne se le voient pas proposer : l'invitation tombe exactement sur ceux
        // qui ne jouent pas (récits 19 et 20).
        $playing = $this->campsOfTheNextMatch();
        $public = [];

        foreach (self::ROOM as $nickname) {
            $invited = $this->betsOnTheMatch($nickname);

            self::assertSame(
                !\in_array($nickname, $playing, true),
                $invited,
                $invited
                    ? $nickname.' est invité à miser sur le match de son équipe.'
                    : $nickname.' n\'est d\'aucun des deux camps et n\'est pas invité à miser.',
            );

            if ($invited) {
                $public[] = $nickname;
            }
        }

        // Un seul, et c'est le maximum qu'une salle de cinq permette : deux
        // équipes de deux laissent une personne hors des camps. À huit
        // téléphones, le dimanche retrouve un vrai public (README, #28).
        self::assertGreaterThanOrEqual(1, \count($public), 'Le match ne trouve aucun parieur éligible.');

        $before = $this->purses();
        $champions = $this->settlesTheFirstMatch();

        // La prime va à chaque membre de l'équipe gagnante (`team_match_won`).
        foreach ($champions as $champion) {
            self::assertSame(
                $before[$champion] + 10,
                $this->balanceOf($champion),
                $champion.' n\'a pas touché la prime de son équipe.',
            );
        }

        // Le classement par équipe s'ouvre au premier match réglé.
        $this->on(self::ROOM[2]);
        $crawler = $this->client->request('GET', $this->url('/rankings?tab=teams'));

        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('#player-board-teams .board-list__row'));

        // Dimanche soir : le seul match du tour est joué, et le
        // commissaire lit qu'il ne laisse rien en suspens avant d'appuyer.
        $this->onTheDesk();
        $crawler = $this->client->request('GET', $this->url('/desk/direction'));

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('rien ne reste en suspens', $crawler->filter('.card__hint')->text());

        // Dimanche soir, le seul scrutin, sur tout le catalogue : chacun
        // classe trois jeux, et le jeu apporté par son parrain passe premier
        // sur tous les bulletins. Le mur montre les jeux en lice.
        $this->changesPhase('Dimanche soir — vote du meilleur jeu');
        self::assertSame('vote', $this->event()->getMasterView()->value, 'Le mur ne montre pas le vote.');

        foreach (self::ROOM as $nickname) {
            $this->votes($nickname, self::GIFT);
        }

        $sponsored = $this->balanceOf(self::SPONSOR);

        $this->changesPhase('Dimanche soir — remise des prix');

        // Le dépouillement tombe à la clôture. Le vote ne rapporte plus de
        // jetons (`rewards.best_game` à 0) : ses points vont au classement des
        // créateurs. Le mur passe sur la cérémonie, et le jeu élu reste un
        // secret jusqu'au titre Meilleur créateur (#255).
        self::assertSame($sponsored, $this->balanceOf(self::SPONSOR), 'Le vote a versé des jetons.');
        self::assertSame(MasterView::Ceremony, $this->event()->getMasterView(), 'Le mur ne montre pas la cérémonie.');

        $this->on(self::ROOM[1]);
        $crawler = $this->client->request('GET', $this->url('/vote'));

        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(self::GIFT, $crawler->filter('#vote-result')->text());

        $this->revealsEveryTitle();

        $this->on(self::ROOM[1]);
        $crawler = $this->client->request('GET', $this->url('/rankings?tab=creator'));

        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::SPONSOR, $crawler->filter('#player-board-creator')->text());
    }

    /**
     * Le geste du commissaire : générer le tour, lire l'aperçu, publier.
     *
     * Le jeu se choisit à **chaque** tour, parmi ceux qu'aucun tour ne porte
     * (ADR-025).
     *
     * Rend le jeu que l'aperçu annonce, pour que la traversée vérifie qu'il est
     * bien celui que le desk a choisi.
     */
    private function publishesARound(int $number): string
    {
        $this->onTheDesk();

        $state = Topic::state($this->event()->getId());
        $announced = $this->carriedOn($state);

        $crawler = $this->client->request('GET', $this->url('/desk'));

        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Générer le tour '.$number)->form();
        $chosen = $this->choosesTheGame($crawler, $form);

        $this->client->submit($form);
        $crawler = $this->client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.header__title', 'Tour '.$number.' — aperçu');

        // L'aperçu nomme son jeu et sa file, et rien de plus : un jeu donne un
        // seul tour, donc il n'y a pas de rang à dire (ADR-025).
        $meta = $crawler->filter('.header__meta')->text();

        self::assertStringContainsString('duels à la suite', $meta);

        $this->client->submitForm('Publier le tour '.$number);
        $this->client->followRedirect();

        self::assertResponseIsSuccessful();

        // Le tour publié bascule le mur sur la grille, sans que le commissaire
        // y pense (#97) : la vue part sur le canal de la partie.
        $this->assertTheHubCarried($state, $announced, 'Le tour '.$number.' n\'a rien annoncé sur le canal de la partie.');

        $game = \trim(\explode(' · ', $meta)[0]);

        if (null !== $chosen) {
            self::assertSame($chosen, $game, 'Le tour ne porte pas le jeu que le desk a choisi.');
        }

        return $game;
    }

    /**
     * Le jeu du tour, choisi par le desk — et rendu, pour qu'on vérifie que le
     * tour publié est bien celui-là (récit 4).
     *
     * La liste est là à chaque tour depuis qu'un jeu n'en donne qu'un
     * (ADR-025) ; elle ne manque que lorsqu'il ne reste plus rien à jouer, et
     * `null` dit ce cas-là.
     */
    private function choosesTheGame(Crawler $crawler, Form $form): ?string
    {
        $options = $crawler->filter('input[name="game"]');

        if (0 === $options->count()) {
            self::assertFalse($form->has('game'), 'Le desk demande un jeu sans en proposer aucun.');

            return null;
        }

        // Le dernier de la liste, et non le premier : le premier est coché
        // d'office, celui qu'un navigateur enverrait tout seul, et l'assertion qui suit
        // passerait même si le desk ignorait le champ.
        $last = $options->last();

        self::assertGreaterThan(1, $options->count(), 'Le desk ne propose qu\'un jeu : le choix ne prouve rien.');

        $form->setValues(['game' => (string) $last->attr('value')]);

        // Le jeu se choisit en touchant sa carte (#166) : son nom est sur
        // l'étiquette du bouton radio.
        return \trim($crawler->filter(\sprintf('label[for="%s"] .pick__name', (string) $last->attr('id')))->text());
    }

    /**
     * Le greffier saisit tous les duels qui attendent, dans l'ordre de la file,
     * et rend le vainqueur de chacun.
     *
     * La liste est relue à chaque tour de boucle : un duel réglé quitte l'onglet
     * « à saisir », et c'est cette sortie qui fait terminer la boucle.
     *
     * @return list<string>
     */
    private function scoresEveryDuel(): array
    {
        $this->onTheDesk();

        $winners = [];

        // Bornée par l'effectif : cinq joueurs donnent deux duels ordinaires et
        // un duel joker, tous trois à saisir, et un duel réglé quitte la file. La borne est là pour qu'une file qui
        // ne se viderait pas fasse rougir la suite au lieu de la faire pendre.
        for ($settled = 0; $settled <= \count(self::ROOM); ++$settled) {
            $crawler = $this->client->request('GET', $this->url('/desk/scoring'));

            self::assertResponseIsSuccessful();

            $queue = $crawler->filter('.list a.row--tap');

            if (0 === $queue->count()) {
                return $winners;
            }

            $winners[] = $this->settles($queue->first()->link());
        }

        self::fail('La file du greffier ne se vide pas.');
    }

    /**
     * Un duel mené jusqu'au verdict, le premier camp l'emportant chaque fois.
     */
    private function settles(Link $link): string
    {
        $ranking = Topic::ranking($this->event()->getId());
        $recomputed = $this->carriedOn($ranking);

        $crawler = $this->client->click($link);

        self::assertResponseIsSuccessful();

        // Rien n'est attendu sur `duel/{id}` : le canal est ouvert à l'abonnement
        // (doc/07 §2) mais aucun publieur n'y écrit dans le MVP — le score va au
        // canal privé de chaque joueur et à celui de la partie pour le mur.
        $winner = $this->leadsToTheVerdict($crawler, 'Confirmer le résultat');

        // Un duel réglé recalcule le classement, et le classement se pousse :
        // les téléphones ouverts dessus n'ont pas à recharger.
        $this->assertTheHubCarried($ranking, $recomputed, 'Le verdict n\'a pas rafraîchi le classement.');

        return $winner;
    }

    /**
     * La rencontre menée manche après manche jusqu'au verdict, le premier camp
     * l'emportant chaque fois. Rend le nom du vainqueur.
     *
     * Duel ou match d'équipe, c'est le même écran et la même boucle — le
     * greffier n'en apprend qu'un (récit 21). Seul le bouton de la manche
     * décisive change de libellé : un match engage une prime par joueur, et il
     * le dit.
     *
     * Deux chemins, et la traversée passe par les deux : une manche ordinaire
     * part d'un pouce, la manche décisive passe d'abord par l'écran qui dit ce
     * qu'elle engage.
     */
    private function leadsToTheVerdict(Crawler $crawler, string $confirm): string
    {
        $winner = \trim($crawler->filter('.tally__name--a')->text());

        // Bornée par le format de l'édition, qu'on lit plutôt que de le
        // compter : le premier `.tap` est toujours celui du camp A, donc ce
        // camp balaie, et il lui faut `legs_to_win` tours. La boucle sert les
        // deux journées, qui n'ont pas le même format (#134) : on prend le
        // plus long des deux, et la sortie par `.tap` absent arrête l'autre.
        $config = self::getContainer()->get(BetclashConfig::class);
        $legsToWin = \max($config->defaultRules->duels->legsToWin, $config->defaultRules->teams->legsToWin);

        for ($leg = 0; $leg < $legsToWin; ++$leg) {
            $tap = $crawler->filter('.tap')->first();

            if (0 === $tap->count()) {
                break;
            }

            if ('a' === $tap->nodeName()) {
                $crawler = $this->client->click($tap->link());

                self::assertResponseIsSuccessful();
                self::assertSelectorTextContains('.verdict__who', $winner.' gagne');

                $this->client->submitForm($confirm);
            } else {
                $this->client->submit($crawler->filter('.taps__form')->first()->form());
            }

            $crawler = $this->client->followRedirect();

            self::assertResponseIsSuccessful();
        }

        self::assertStringContainsString($winner.' gagne', $crawler->filter('.card')->text());

        return $winner;
    }

    /**
     * Miser depuis un téléphone, sur un duel où son porteur ne joue pas.
     *
     * La grille du tour est le seul chemin employé : c'est elle qui invite à
     * parier, et elle n'invite jamais sur le duel du lecteur (#95).
     */
    private function bets(string $nickname, int $amount): void
    {
        $this->on($nickname);
        $crawler = $this->client->request('GET', $this->url('/round'));

        self::assertResponseIsSuccessful();

        $invitations = $crawler->filter('a.grid-duel')
            ->reduce(static fn (Crawler $card): bool => \str_contains($card->text(), 'Parier sur ce duel'));

        self::assertGreaterThan(0, $invitations->count(), $nickname.' n\'est invité à parier sur aucun duel.');

        // Et sa propre ligne ne l'invite pas : on ne parie pas sur son duel
        // (récit 7, #95). Sans cette assertion, la disparition du garde-fou
        // laisserait la traversée verte — c'est le premier duel venu qu'elle
        // prend ensuite.
        $his = $crawler->filter('.grid-duel')->reduce(
            static fn (Crawler $card): bool => \str_contains($card->text(), $nickname),
        );

        self::assertGreaterThan(0, $his->count(), $nickname.' ne se trouve pas dans la grille.');
        self::assertStringNotContainsString(
            'Parier sur ce duel',
            $his->text(),
            $nickname.' est invité à parier sur son propre duel.',
        );

        $crawler = $this->client->click($invitations->first()->link());

        self::assertResponseIsSuccessful();

        $market = Topic::market($this->event()->getId(), $this->lastSegmentOfTheUrl());
        $moved = $this->carriedOn($market);

        $camps = $crawler->filter('.slip__camps input.segment__radio:not([disabled])');

        self::assertGreaterThan(0, $camps->count(), $nickname.' ne se voit proposer aucun camp.');

        $camp = (string) $camps->first()->attr('value');

        $this->client->submitForm('Miser', ['outcome' => $camp, 'amount' => (string) $amount]);
        $crawler = $this->client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.mine', 'sur');

        // Une mise de plus déplace la cote de toute la salle : le marché le dit
        // sur son propre canal, et pas sur celui de la partie.
        $this->assertTheHubCarried($market, $moved, 'La mise de '.$nickname.' n\'a pas bougé le marché.');

        // Sur quel camp il a misé : le règlement du duel s'apprécie là-dessus,
        // et le libellé d'un camp de duel est le pseudo du joueur. Depuis #162,
        // l'étiquette du camp est sa tuile : le pseudo y a sa propre case, à
        // côté de la cote.
        $this->backed[$nickname] = \trim($crawler->filter('label[for="camp-'.$camp.'"] .camp__label')->text());
    }

    /**
     * Voter, depuis un téléphone : le jeu apporté d'abord, puis deux autres.
     *
     * Le bulletin est celui de l'écran — trois listes déroulantes et un bouton,
     * les Live Components étant coupés (doc/13 §1). Le parrain, lui, ne trouve
     * pas son jeu sur son propre bulletin : on ne vote pas pour soi.
     */
    private function votes(string $nickname, string $gift): void
    {
        $this->on($nickname);
        $crawler = $this->client->request('GET', $this->url('/vote'));

        self::assertResponseIsSuccessful();

        $games = [];

        foreach ($crawler->filter('#vote-first option') as $option) {
            $node = new Crawler($option);
            $value = (string) $node->attr('value');

            if ('' !== $value) {
                $games[\trim($node->text())] = $value;
            }
        }

        self::assertSame(
            self::SPONSOR !== $nickname,
            isset($games[$gift]),
            self::SPONSOR === $nickname
                ? 'Le parrain se voit proposer son propre jeu.'
                : $nickname.' ne se voit pas proposer '.$gift.'.',
        );

        // Le jeu apporté passe premier partout où il est proposé : il gagnera
        // le scrutin sur les seules voix des autres.
        $order = \array_keys($games);

        if (self::SPONSOR !== $nickname) {
            $order = \array_merge([$gift], \array_diff($order, [$gift]));
        }

        self::assertGreaterThanOrEqual(3, \count($order), 'Le scrutin ne propose pas trois jeux.');

        $this->client->submitForm('Enregistrer mon vote', [
            'first' => $games[$order[0]],
            'second' => $games[$order[1]],
            'third' => $games[$order[2]],
        ]);
        $this->client->followRedirect();

        self::assertResponseIsSuccessful();
    }

    /**
     * Les cinq titres, révélés un par un depuis le desk, et le mur qui suit.
     *
     * Ils sont calculés à l'ouverture de la remise des prix : le desk n'a plus
     * qu'un bouton, appuyé cinq fois (MVP-24).
     */
    private function revealsEveryTitle(): void
    {
        $this->onTheDesk();

        // Le mur est déjà sur la cérémonie : l'ouverture de la remise des prix
        // l'y a mis (ADR-052). Il ne reste au commissaire qu'à révéler.
        $crawler = $this->client->request('GET', $this->url('/desk/ceremony'));

        self::assertResponseIsSuccessful();
        self::assertCount(5, $crawler->filter('.board-section .row'));

        $revealed = [];

        while (1 === $crawler->filter('.desk-ceremony__next')->count()) {
            $revealed[] = \trim($crawler->filter('.desk-ceremony__next')->text());

            $this->client->submitForm('Révéler le titre suivant');
            $crawler = $this->client->followRedirect();

            self::assertResponseIsSuccessful();
        }

        self::assertCount(5, $revealed, 'La cérémonie n\'a pas décerné les cinq titres.');
        self::assertSelectorTextContains('.desk-ceremony__done', 'Tous les titres sont décernés.');

        // Le mur montre le dernier titre découvert, en grand. Il a son propre
        // bocal — vide de toute session, et le jeton signé pour seule clé.
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $this->url('/master?t='.self::MASTER_TOKEN));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.master-ceremony__title', $revealed[4]);
        self::assertSelectorTextContains('.master-ceremony__eyebrow', 'Titre 5 sur 5');
    }

    /**
     * Les joueurs des deux camps du premier match de la file : ceux-là misent
     * sur les autres matchs, jamais sur le leur.
     *
     * @return list<string>
     */
    private function campsOfTheNextMatch(): array
    {
        $this->onTheDesk();
        $crawler = $this->client->request('GET', $this->url('/desk/matches'));

        self::assertResponseIsSuccessful();

        $camps = \explode(' — ', \trim($crawler->filter('.list a.row--tap')->first()->filter('.row__nickname')->text()));

        self::assertCount(2, $camps, 'La file des matchs ne nomme pas deux camps.');

        return \array_merge($this->membersOf($camps[0]), $this->membersOf($camps[1]));
    }

    /** Le commissaire ouvre les paris du premier match de la file, au mur. */
    private function opensTheBetsOfTheNextMatch(): void
    {
        $this->onTheDesk();
        $crawler = $this->client->request('GET', $this->url('/desk/matches'));
        $this->client->click($crawler->filter('.list a.row--tap')->first()->link());
        $this->client->submitForm('Ouvrir les paris au mur');

        self::assertResponseRedirects();
        self::assertStringContainsString('Pariez sur vos téléphones', $this->client->request('GET', $this->url('/master?t='.self::MASTER_TOKEN))->filter('body')->text());
    }

    /**
     * Miser sur le match du dimanche, si l'écran le propose : un membre des
     * deux camps n'y est pas invité (MVP-21). Rend vrai si la mise est passée.
     */
    private function betsOnTheMatch(string $nickname): bool
    {
        $this->on($nickname);
        $crawler = $this->client->request('GET', $this->url());

        self::assertResponseIsSuccessful();

        $invitation = $crawler->filter('#ton-match a.button')->reduce(
            static fn (Crawler $button): bool => \str_contains($button->text(), 'Parie sur ce match'),
        );

        if (0 === $invitation->count()) {
            return false;
        }

        $crawler = $this->client->click($invitation->link());

        self::assertResponseIsSuccessful();

        $camps = $crawler->filter('.slip__camps input.segment__radio:not([disabled])');

        self::assertGreaterThan(0, $camps->count(), $nickname.' ne se voit proposer aucun camp sur le match.');

        $this->client->submitForm('Miser', ['outcome' => (string) $camps->first()->attr('value'), 'amount' => '5']);
        $this->client->followRedirect();

        self::assertResponseIsSuccessful();

        return true;
    }

    /**
     * Le greffier mène le premier match au verdict, le premier camp l'emportant.
     *
     * Rend les pseudos des membres de l'équipe gagnante : c'est à eux que la
     * prime revient, un par un.
     *
     * @return list<string>
     */
    private function settlesTheFirstMatch(): array
    {
        $this->onTheDesk();
        $crawler = $this->client->request('GET', $this->url('/desk/matches'));

        self::assertResponseIsSuccessful();

        $crawler = $this->client->click($crawler->filter('.list a.row--tap')->first()->link());

        self::assertResponseIsSuccessful();

        // Un seul appui ferme les paris et lance le match (#294) : la saisie
        // vient après.
        $this->client->submitForm('Fermer les paris et lancer le match');
        $crawler = $this->client->followRedirect();

        // Le bouton de la manche décisive nomme le vainqueur et son score : on
        // le désigne par ce qu'il a de stable.
        return $this->membersOf($this->leadsToTheVerdict($crawler, 'Confirmer ·'));
    }

    /**
     * Les pseudos d'une équipe, lus sur l'écran des équipes du desk.
     *
     * @return list<string>
     */
    private function membersOf(string $team): array
    {
        $this->onTheDesk();
        $crawler = $this->client->request('GET', $this->url('/desk/teams'));

        self::assertResponseIsSuccessful();

        $members = [];
        $rows = $crawler->filter('.list form');

        for ($index = 0; $index < $rows->count(); ++$index) {
            $row = $rows->eq($index);
            $chosen = $row->filter('option[value="'.$this->chosenTeam($row->filter('button')->form()).'"]');

            if (1 === $chosen->count() && $team === \trim($chosen->text())) {
                // Le pseudo est précédé du glyphe de l'avatar : il n'en fait
                // pas partie.
                $members[] = \trim((string) \preg_replace('/^\S+\s+/u', '', $row->filter('.row__nickname')->text()));
            }
        }

        self::assertNotSame([], $members, 'L\'équipe '.$team.' n\'a aucun membre.');

        return $members;
    }

    /**
     * Les quatre équipes et leurs capitaines, puis la répartition du reste.
     *
     * Les capitaines proposés viennent du classement : le commissaire les
     * valide tels quels, ce que la salle fait quand le draft a suivi le rang.
     */
    private function composesTheTeams(): void
    {
        $this->onTheDesk();
        $ranked = $this->individualRanking();
        $crawler = $this->client->request('GET', $this->url('/desk/teams'));

        self::assertResponseIsSuccessful();

        // Les capitaines sont proposés depuis le classement, du premier au
        // dernier : le commissaire valide ce que la salle a déjà décidé, sans
        // retaper le draft fait à voix haute (récit 17).
        self::assertSame(
            \array_slice($ranked, 0, 2),
            $this->proposedCaptains($crawler),
            'Les capitaines proposés ne suivent pas le classement.',
        );

        // Cinq joueurs par équipes de quatre : il s'en forme deux, et le desk
        // annonce ce que ça coûtera au dimanche avant qu'on pose quoi que ce
        // soit (#137).
        self::assertStringContainsString(
            '2 équipes, donc 1 match par tour du dimanche',
            \preg_replace('/\s+/u', ' ', $crawler->filter('.board-section')->first()->text()) ?? '',
        );

        $this->client->submit($crawler->selectButton('Former les 2 équipes')->form());
        $crawler = $this->client->followRedirect();

        self::assertResponseIsSuccessful();

        // Deux capitaines posés, trois joueurs à répartir derrière eux.
        self::assertStringContainsString('3 joueurs encore sans équipe', $crawler->filter('.desk-stat')->text());

        // Deux d'entre eux rejoignent une équipe chacun ; le dernier reste au
        // bandeau des restants — un joueur qu'aucune équipe ne prend est permis
        // (ADR-015), et c'est lui qui tiendra le marché du seul match, tous les
        // autres étant en lice.
        foreach ([0, 1] as $team) {
            $this->client->submit($this->assignmentOfTheUnassigned($crawler, $team));
            $crawler = $this->client->followRedirect();

            self::assertResponseIsSuccessful();
        }

        self::assertStringContainsString('1 joueur encore sans équipe', $crawler->filter('.desk-stat')->text());

        // Deux équipes à deux joueurs, là où la taille figée à quatre équipes
        // donnait une équipe à deux et trois à un seul joueur (#137).
        $sizes = $crawler->filter('.list .row__role')->each(static fn (Crawler $row): string => \trim($row->text()));

        self::assertCount(2, $sizes);
        self::assertCount(2, \array_filter($sizes, static fn (string $size): bool => \str_starts_with($size, '2 joueurs')));
    }

    /**
     * L'équipe que la liste déroulante d'une ligne porte, vide si le joueur
     * n'en a pas encore.
     *
     * `Form::get()` rend un champ ou un tableau de champs, selon le nom : une
     * liste simple n'est jamais qu'un champ, et il faut le dire pour que
     * l'analyse tienne.
     */
    private function chosenTeam(Form $form): string
    {
        $field = $form->get('team');

        self::assertInstanceOf(ChoiceFormField::class, $field);

        $chosen = $field->getValue();

        self::assertIsString($chosen);

        return $chosen;
    }

    /**
     * Les capitaines que le desk propose, dans l'ordre des équipes : l'option
     * retenue de chaque liste déroulante, débarrassée de son glyphe d'avatar.
     *
     * @return list<string>
     */
    private function proposedCaptains(Crawler $crawler): array
    {
        $captains = $crawler->filter('select[name="captains[]"] option[selected]')->each(
            static fn (Crawler $option): string => \trim((string) \preg_replace('/^\S+\s+/u', '', $option->text())),
        );

        self::assertCount(2, $captains, 'Le desk ne propose pas deux capitaines.');

        return $captains;
    }

    /**
     * Les pseudos du classement individuel, du premier au dernier.
     *
     * @return list<string>
     */
    private function individualRanking(): array
    {
        $crawler = $this->client->request('GET', $this->url('/rankings'));

        self::assertResponseIsSuccessful();

        return \array_keys($this->standingsOf($crawler));
    }

    /**
     * Le formulaire du joueur qu'aucune équipe ne porte, prêt à être posté vers
     * la première équipe : une liste laissée sur « sans équipe » est la seule
     * marque qu'il reste quelqu'un à placer.
     */
    private function assignmentOfTheUnassigned(Crawler $crawler, int $team = 0): Form
    {
        $rows = $crawler->filter('.list form');

        for ($index = 0; $index < $rows->count(); ++$index) {
            $form = $rows->eq($index)->filter('button')->form();

            if ('' !== $this->chosenTeam($form)) {
                continue;
            }

            // Les équipes de sa propre ligne : celle d'un capitaine n'offre
            // que la sienne.
            $teams = $rows->eq($index)->filter('select[name="team"] option')->reduce(
                static fn (Crawler $option): bool => '' !== (string) $option->attr('value'),
            );

            self::assertGreaterThan($team, $teams->count(), 'Aucune équipe où placer le joueur restant.');

            $form->setValues(['team' => (string) $teams->eq($team)->attr('value')]);

            return $form;
        }

        self::fail('Tous les joueurs ont déjà une équipe : il n\'y a rien à répartir.');
    }

    /**
     * Le commissaire ferme la phase en cours et ouvre la suivante, en assumant
     * ce que la clôture emporte.
     */
    /**
     * Le geste du dimanche matin, au desk : la section Les tours propose les
     * jeux d'équipe, on génère le tour 1, on le relit, on le publie.
     */
    private function publishesTheFirstTeamRound(): void
    {
        $this->onTheDesk();
        $this->client->request('GET', $this->url('/desk'));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.header__meta', "0 tour d'équipes publié");

        $this->client->submitForm('Générer le tour 1');
        $this->client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.header__meta', '1 match à la suite');

        $this->client->submitForm('Publier le tour 1');
        $this->client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.header__meta', "1 tour d'équipes publié");
    }

    private function changesPhase(string $following): void
    {
        $this->onTheDesk();
        $this->client->request('GET', $this->url('/desk/direction'));

        self::assertResponseIsSuccessful();

        $this->client->clickLink('Passer à la phase suivante');
        $this->client->submitForm('Confirmer le passage');
        $crawler = $this->client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertStringContainsString($following, $crawler->filter('.screen')->text());

        // Rien n'est attendu sur le canal de la partie : changer de phase n'est
        // pas un moment du programme. Ce sont le tour publié, les équipes
        // formées et les coups d'envoi qui bougent le mur (ADR-020), et la
        // traversée les vérifie là où ils tombent. Un téléphone resté sur
        // l'écran de la phase close ne l'apprend donc pas tout seul : c'est le
        // filet de secours qui le rattrape, en rechargeant l'écran resté muet
        // (MVP-28, #29).
    }

    /**
     * Le joueur que l'application a nommé pour **tenir** le joker, à ce tour-ci.
     *
     * Il se lit dans la file du greffier, à la mention qui suit son pseudo : un
     * duel joker se saisit comme un autre, donc il peut être dans n'importe
     * lequel des trois onglets (ADR-027).
     */
    private function jokerOf(int $round): string
    {
        $this->onTheDesk();

        // Les trois onglets : un duel joker se saisit comme un autre depuis
        // #135, donc il est à saisir tant qu'il n'est pas réglé — et c'est la
        // mention à côté du pseudo qui le désigne, plus son état.
        $holders = [];

        foreach (['todo', 'running', 'done'] as $tab) {
            $crawler = $this->client->request('GET', $this->url('/desk/scoring?tab='.$tab));

            self::assertResponseIsSuccessful();

            foreach ($crawler->filter('.list .row--duel') as $node) {
                $row = new Crawler($node);

                if (!\str_contains($row->filter('.row__role')->text(), \sprintf('Tour %d', $round))) {
                    continue;
                }

                foreach (\explode(' — ', \trim($row->filter('.row__nickname')->text())) as $camp) {
                    if (\str_ends_with($camp, '(joker)')) {
                        $holders[] = \trim(\str_replace('(joker)', '', $camp));
                    }
                }
            }
        }

        self::assertCount(1, $holders, \sprintf('Le tour %d n\'a pas exactement un joker.', $round));

        return $holders[0];
    }

    /**
     * Le classement individuel tel que le tableau l'affiche : pseudo → points.
     *
     * @return array<string, string>
     */
    private function standingsOf(Crawler $crawler): array
    {
        $standings = [];

        // Le téléphone range le classement en cartes depuis #189 : le pseudo
        // et les points ont chacun leur case.
        foreach ($crawler->filter('#player-board-individual .board-list__row') as $row) {
            $cells = new Crawler($row);

            $standings[\trim($cells->filter('.board-list__who')->text())] = \trim($cells->filter('.board-list__number')->text());
        }

        return $standings;
    }

    /**
     * Un joueur a perdu sa session — batterie à plat, onglet fermé — et le
     * commissaire lui redonne un lien depuis le desk (MVP-19, doc/05 §7).
     *
     * Ce qu'on vérifie n'est pas la forme de l'URL, que `RecoveryLinkTest`
     * couvre déjà, mais qu'un téléphone repart avec **sa** journée : les mêmes
     * jetons, le même duel, les mêmes mises.
     */
    private function recoversAPhone(string $nickname): void
    {
        $this->on($nickname);
        $crawler = $this->client->request('GET', $this->url('/me'));

        self::assertResponseIsSuccessful();

        $balance = $this->balanceOf($nickname);
        $duels = $crawler->filter('#me-duels')->text();
        $bets = $crawler->filter('#me-bets')->text();

        $this->onTheDesk();
        $this->client->request('GET', $this->url('/desk/direction'));

        self::assertResponseIsSuccessful();

        $this->client->clickLink('Nouveau lien pour '.$nickname);
        $this->client->submitForm('Confirmer le nouveau lien');
        $crawler = $this->client->followRedirect();

        self::assertResponseIsSuccessful();

        $link = (string) $crawler->filter('.recovery__qr')->attr('data-recovery-url');

        self::assertNotSame('', $link, 'Le desk n\'a pas donné de lien de reprise.');

        // Le téléphone repart nu : plus un cookie, et ce lien pour seule clé.
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $link);

        self::assertResponseIsSuccessful();

        $this->client->submitForm('Reprendre ma place');
        $this->client->followRedirect();

        self::assertResponseIsSuccessful();

        // La reprise a ouvert une autre session : c'est elle, désormais, qui
        // fait de ce bocal le téléphone de ce joueur.
        $this->phones[$nickname] = $this->client->getCookieJar()->all();

        $crawler = $this->client->request('GET', $this->url('/me'));

        self::assertResponseIsSuccessful();
        self::assertSame($balance, $this->balanceOf($nickname), $nickname.' a perdu ses jetons en reprenant sa place.');
        self::assertSame($duels, $crawler->filter('#me-duels')->text(), $nickname.' ne retrouve pas son duel.');
        self::assertSame($bets, $crawler->filter('#me-bets')->text(), $nickname.' ne retrouve pas ses mises.');
    }

    /**
     * Ce que le téléphone dit à son porteur de sa propre rencontre : contre
     * qui, et à quel rang de passage (récit 5).
     *
     * Plus personne n'est sans adversaire depuis #135 : le joueur que
     * l'effectif impair laissait seul en a un, nommé par l'application, et
     * l'écran de celui qui **tient** le joker montre son duel à lui d'abord.
     * L'assertion vaut donc pour toute la salle, sans exception à ménager.
     */
    private function readsHisOwnDuel(string $nickname): void
    {
        $crawler = $this->client->request('GET', $this->url());

        self::assertResponseIsSuccessful();

        $focus = $crawler->filter('#ton-duel');

        self::assertCount(1, $focus, $nickname.' n\'a pas d\'écran « ton duel ».');

        // La mention « (joker) » suit le pseudo quand l'adversaire tient le
        // joker : c'est le nom qu'on compare, pas la mention.
        $opponent = \trim(\str_replace('(joker)', '', $focus->filter('.focus__opponent')->text()));

        self::assertContains($opponent, self::ROOM, $nickname.' ne lit pas le nom de son adversaire.');
        self::assertNotSame($nickname, $opponent, $nickname.' est apparié avec lui-même.');
        self::assertMatchesRegularExpression(
            '/Passage \d/',
            $focus->filter('.focus__where')->text(),
            $nickname.' ne sait pas quand il passe.',
        );
    }

    /**
     * Ce que le hub a porté sur un canal depuis le début de la traversée, dans
     * l'ordre des publications.
     *
     * L'espion accumule d'un bout à l'autre — il n'y a qu'un cas de test —, on
     * le prend donc deux fois, avant et après le geste.
     *
     * @return list<string>
     */
    private function carriedOn(string $topic): array
    {
        return \array_map(static fn (Update $update): string => $update->getData(), SpyHub::on($topic));
    }

    /**
     * Le geste a publié sur ce canal, et ce qui est parti est bien un fragment
     * à poser sur un écran.
     *
     * On lit la charge utile, et pas seulement le compte : un canal qui
     * publierait du vide passerait un compteur sans rien repeindre.
     *
     * @param list<string> $before ce que `carriedOn()` rendait avant le geste
     */
    private function assertTheHubCarried(string $topic, array $before, string $message): void
    {
        $after = $this->carriedOn($topic);

        self::assertGreaterThan(\count($before), \count($after), $message);
        self::assertStringContainsString('<turbo-stream', (string) \end($after), $message);
    }

    /**
     * L'identifiant que porte l'URL de la page ouverte — celui du marché sur le
     * bulletin, celui du duel sur la saisie.
     *
     * C'est la seule façon de nommer leur canal Mercure sans aller le chercher
     * en base, et la page l'affiche déjà : le lire ici ne triche pas.
     */
    private function lastSegmentOfTheUrl(): Uuid
    {
        $path = \parse_url($this->client->getRequest()->getUri(), \PHP_URL_PATH);

        self::assertIsString($path);

        return Uuid::fromString(\basename($path));
    }

    /** Le solde d'un participant, tel que le livre de comptes le somme. */
    private function balanceOf(string $nickname): int
    {
        return self::getContainer()->get(BalanceReaderInterface::class)->balance($this->participant($nickname));
    }

    private function participant(string $nickname): Participant
    {
        $participant = self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Participant::class)
            ->findOneBy(['nicknameKey' => Nickname::fromString($nickname)->key]);

        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }

    /** Les cinq entrent, chacun sur son téléphone. */
    private function everyoneEnters(): void
    {
        foreach (self::ROOM as $nickname) {
            $this->joins($nickname);
        }
    }

    /**
     * Rejoindre par le formulaire, puis garder les cookies de ce téléphone :
     * c'est eux, et rien d'autre, qui font un joueur reconnu d'une requête à
     * l'autre.
     */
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

        $this->phones[$nickname] = $this->client->getCookieJar()->all();
    }

    /**
     * Reprendre le téléphone de quelqu'un : on repose ses cookies dans le
     * bocal, et la requête suivante est la sienne.
     */
    private function on(string $nickname): void
    {
        $jar = $this->client->getCookieJar();
        $jar->clear();

        foreach ($this->phones[$nickname] as $cookie) {
            $jar->set($cookie);
        }
    }

    /**
     * Le desk se gagne sur le téléphone du commissaire, par le mot de passe.
     * Le drapeau staff vit sur sa session : le bocal ne change pas, mais ses
     * requêtes suivantes ouvrent le desk.
     */
    private function takesTheDesk(): void
    {
        $this->on(self::DESK);
        $this->client->request('GET', $this->url('/staff'));
        $this->client->submitForm('Entrer comme commissaire', ['password' => self::PASSWORD]);
        $this->client->followRedirect();

        self::assertResponseIsSuccessful();

        // La promotion a réécrit la session : on garde le bocal à jour, sans
        // quoi un retour sur ce téléphone perdrait le desk.
        $this->phones[self::DESK] = $this->client->getCookieJar()->all();
    }

    /**
     * Le desk inscrit au catalogue un jeu qu'un joueur a apporté, dans un
     * format : il sera du scrutin de ce format (`VoteScope`).
     */
    private function addsAGame(string $sponsor, string $name, string $format): void
    {
        $this->onTheDesk();
        $this->client->request('GET', $this->url('/desk/games'));

        self::assertResponseIsSuccessful();

        $this->client->submitForm('Ajouter au catalogue', [
            'name' => $name,
            'sponsor' => $this->participant($sponsor)->getId()->toRfc4122(),
            'material' => 'Un bouchon de liège, une planche inclinée, six pions.',
            'rules' => "Chacun lance son bouchon depuis la ligne.\nUn ricochet vaut double.",
            'win' => 'Le plus de pions touchés en six lancers.',
            'format' => $format,
            'duration' => '5',
        ]);
        $crawler = $this->client->followRedirect();

        self::assertResponseIsSuccessful();
        // Le jeu entre dans la section de son format (#149) : on le cherche
        // sur toute la page.
        self::assertStringContainsString($name, $crawler->filter('.screen')->text());
    }

    /** Le desk refuse un second jeu au même parrain, et le dit. */
    private function isRefusedASecondGame(string $sponsor, string $name): void
    {
        $this->onTheDesk();
        $crawler = $this->client->request('GET', $this->url('/desk/games'));

        self::assertResponseIsSuccessful();
        // Son nom est grisé dans la liste des parrains : l'écran le dit avant
        // qu'on essaie. Celle du formulaire d'ajout : chaque jeu sans parrain
        // porte aussi la sienne (#231).
        self::assertCount(1, $crawler->filter(\sprintf('form[action$="/desk/games/add"] select[name="sponsor"] option[value="%s"][disabled]', $this->participant($sponsor)->getId()->toRfc4122())));

        // Et le serveur le refuse quand même, si la liste est contournée.
        $this->client->request('POST', $this->url('/desk/games/add'), [
            '_csrf_token' => $crawler->filter('form[action$="/desk/games/add"] input[name="_csrf_token"]')->attr('value'),
            'name' => $name,
            'sponsor' => $this->participant($sponsor)->getId()->toRfc4122(),
            'material' => 'Un bouchon de liège.',
            'rules' => 'Chacun lance son bouchon.',
            'win' => 'Le plus de pions touchés.',
            'format' => 'team',
            'duration' => '5',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.screen', 'un joueur n\'amène qu\'un jeu');
    }

    /**
     * La cagnotte de chacun, à cet instant.
     *
     * @return array<string, int>
     */
    private function purses(): array
    {
        $purses = [];

        foreach (self::ROOM as $nickname) {
            $purses[$nickname] = $this->balanceOf($nickname);
        }

        return $purses;
    }

    /** Revenir sur le téléphone qui tient le desk. */
    private function onTheDesk(): void
    {
        $this->on(self::DESK);
    }

    private function url(string $path = ''): string
    {
        return '/e/'.$this->code.$path;
    }

    private function event(): Event
    {
        $event = self::getContainer()->get(EventRepository::class)->findOneBy(['joinCode' => $this->code]);

        self::assertInstanceOf(Event::class, $event);

        return $event;
    }
}
