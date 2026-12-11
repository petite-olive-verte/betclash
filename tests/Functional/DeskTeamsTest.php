<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\MasterView;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Core\Service\WithdrawParticipant;
use App\Module\Duels\Domain\RankingRow;
use App\Module\Duels\Entity\RankingSnapshot;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Repository\TeamMemberRepository;
use App\Module\Teams\Repository\TeamRepository;
use App\Module\Teams\Service\ComposeTeams;
use App\Tests\Support\Avatars;
use App\Tests\Support\PublishesTeamRounds;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

/**
 * L'onglet « Équipes » du desk (MVP-20).
 *
 * Le draft se dit à voix haute et le commissaire enregistre : on regarde ce
 * qu'il obtient en appuyant, et ce qu'on lui refuse. C'est un écran tenu
 * debout, au milieu du bruit, un samedi soir.
 */
final class DeskTeamsTest extends WebTestCase
{
    use PublishesTeamRounds;
    use StartsTheGame;

    private const string PASSWORD = 'change-moi';

    /** Les joueurs entrés dans la partie, dans l'ordre où ils arrivent. */
    private const array ROSTER = ['Alice', 'Bob', 'Chloé', 'David', 'Eva', 'Malo'];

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
            $this->client->getCookieJar()->clear();
        }

        $this->joins('Olive');

        // La salle est au complet : le commissaire lance la partie, sans quoi
        // le desk des équipes n'a rien à générer du tout (MVP-19b, #96). Ce
        // qu'il dit avant le lancement, c'est `BeforeTheStartTest` qui le
        // regarde.
        self::startTheGameOf($this->code);

        $this->takesTheDesk();
    }

    #[TestDox("Un joueur sans le mot de passe n'atteint pas les équipes")]
    public function testAPlayerWithoutThePasswordDoesNotReachTheTeams(): void
    {
        $this->client->getCookieJar()->clear();
        $this->joins('Curieuse');

        $this->client->request('GET', $this->teams());

        self::assertResponseRedirects('/e/'.$this->code.'/staff');
    }

    #[TestDox('La taille du fichier de configuration est celle proposée d\'entrée')]
    public function testTheConfiguredSizeIsTheOneProposedFirst(): void
    {
        // Sept joueurs par équipes de quatre : deux équipes, l'une de quatre
        // et l'autre de trois. C'est `teams.size` qui le propose, et le
        // commissaire qui le change.
        $crawler = $this->client->request('GET', $this->teams());

        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('select[name="captains[]"]'));
        self::assertSelectorExists('button:contains("Former les 2 équipes")');
    }

    #[TestDox('Changer la taille change le nombre de cases de capitaine')]
    public function testChangingTheSizeChangesTheNumberOfCaptainSlots(): void
    {
        $crawler = $this->client->request('GET', $this->teams().'?size=2');

        // Sept joueurs par équipes de deux donneraient trois équipes et demie :
        // il s'en forme trois, dont une à trois joueurs.
        self::assertCount(3, $crawler->filter('select[name="captains[]"]'));
        self::assertSelectorExists('button:contains("Former les 3 équipes")');
    }

    #[TestDox('L\'écran annonce ce que la taille choisie coûtera au dimanche')]
    public function testTheScreenAnnouncesWhatTheChosenSizeWillCostOnSunday(): void
    {
        $crawler = $this->client->request('GET', $this->teams().'?size=2');
        $notes = $crawler->filter('.desk-stat')->each(static fn ($note): string => \preg_replace('/\s+/u', ' ', \trim($note->text())) ?? '');

        // Trois équipes : un match par tour, et une équipe qui se repose à
        // chaque tour. Le nombre de tours vient du catalogue d'équipe, pas de
        // la taille (#148).
        self::assertStringContainsString('3 équipes, donc 1 match par tour du dimanche, et une équipe au repos à chaque tour.', \implode(' ', $notes));

        $crawler = $this->client->request('GET', $this->teams().'?size=4');
        $notes = $crawler->filter('.desk-stat')->each(static fn ($note): string => \preg_replace('/\s+/u', ' ', \trim($note->text())) ?? '');

        self::assertStringContainsString('2 équipes, donc 1 match par tour du dimanche.', \implode(' ', $notes));
    }

    #[TestDox('Une taille qui ne laisserait qu\'une équipe est ramenée à deux équipes')]
    public function testASizeThatWouldLeaveASingleTeamIsBroughtBackToTwo(): void
    {
        // Une équipe unique n'affronte personne : le round robin n'aurait rien
        // à poser, et la salle n'aurait rien à regarder.
        $crawler = $this->client->request('GET', $this->teams().'?size=99');

        self::assertCount(2, $crawler->filter('select[name="captains[]"]'));
    }

    #[TestDox('Former les équipes les pose, nommées d\'après leur capitaine')]
    public function testFormingTheTeamsCreatesThemNamedAfterTheirCaptain(): void
    {
        $this->forms('Alice', 'Bob', 'Chloé');

        self::assertResponseRedirects($this->teams());

        $teams = $this->allTeams();
        self::assertCount(3, $teams);
        self::assertSame(
            ['Équipe Alice', 'Équipe Bob', 'Équipe Chloé'],
            \array_map(static fn (Team $team): string => $team->getName(), $teams),
        );
        self::assertSame([1, 2, 3], \array_map(static fn (Team $team): int => $team->getSeed(), $teams));
    }

    #[TestDox('Le capitaine est membre de sa propre équipe')]
    public function testTheCaptainIsAMemberOfTheirOwnTeam(): void
    {
        $this->forms('Alice', 'Bob', 'Chloé');

        $membership = self::getContainer()->get(TeamMemberRepository::class)->byParticipant($this->event());

        self::assertSame(
            'Équipe Alice',
            $membership[$this->participant('Alice')->getId()->toRfc4122()]->getTeam()->getName(),
        );
    }

    #[TestDox('On ne forme pas les équipes deux fois')]
    public function testTheTeamsAreNotFormedTwice(): void
    {
        $this->forms('Alice', 'Bob', 'Chloé');

        // L'écran retire son formulaire dès que les équipes existent : le
        // second envoi ne peut venir que d'un double appui, d'un retour
        // arrière ou d'un deuxième desk. C'est le serveur qui doit refuser,
        // donc c'est le serveur qu'on interroge.
        $this->client->request('POST', $this->teams().'/create', [
            '_csrf_token' => $this->token(),
            'captains' => \array_map(
                fn (string $nickname): string => $this->participant($nickname)->getId()->toRfc4122(),
                ['Eva', 'Malo', 'Olive'],
            ),
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'déjà constituées');
        self::assertCount(3, $this->allTeams());
    }

    #[TestDox('On ne forme pas plus d\'équipes que l\'effectif n\'en remplit à deux')]
    public function testNoMoreTeamsAreFormedThanTheRosterFillsWithTwoPlayers(): void
    {
        // Sept joueurs ne remplissent que trois équipes de deux. L'écran n'en
        // propose jamais quatre cases ; l'envoi qui les forge est refusé, et
        // le message dit sur quoi bute le commissaire.
        $this->client->request('POST', $this->teams().'/create', [
            '_csrf_token' => $this->token(),
            'captains' => \array_map(
                fn (string $nickname): string => $this->participant($nickname)->getId()->toRfc4122(),
                ['Alice', 'Bob', 'Chloé', 'David'],
            ),
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', '7 joueurs ne remplissent que 3 équipes de 2');
        self::assertSame([], $this->allTeams());
    }

    #[TestDox('Sous quatre joueurs, la section dit pourquoi les équipes ne se forment pas')]
    public function testBelowFourPlayersTheSectionSaysWhyNoTeamIsFormed(): void
    {
        // Quatre forfaits, et il ne reste que trois joueurs : sous quatre, la
        // phase ne se joue pas (#137, seuil ramené à quatre par #233).
        $withdraw = self::getContainer()->get(WithdrawParticipant::class);

        foreach (['David', 'Eva', 'Malo', 'Olive'] as $nickname) {
            $withdraw($this->participant($nickname));
        }

        $crawler = $this->client->request('GET', $this->teams());

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('select[name="captains[]"]'));
        self::assertSelectorTextContains('.card__note', 'Il faut au moins 4 joueurs pour former des équipes, et il y en a 3');
    }

    #[TestDox('Sous quatre joueurs, un envoi forgé ne forme rien non plus')]
    public function testBelowFourPlayersAForgedSubmissionFormsNothingEither(): void
    {
        $token = $this->token();
        $captains = \array_map(
            fn (string $nickname): string => $this->participant($nickname)->getId()->toRfc4122(),
            ['Alice', 'Bob'],
        );

        $withdraw = self::getContainer()->get(WithdrawParticipant::class);

        foreach (['David', 'Eva', 'Malo', 'Olive'] as $nickname) {
            $withdraw($this->participant($nickname));
        }

        $this->client->request('POST', $this->teams().'/create', [
            '_csrf_token' => $token,
            'captains' => $captains,
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'Il faut au moins 4 joueurs dans la partie');
        self::assertSame([], $this->allTeams());
    }

    #[TestDox('Un même capitaine ne mène pas deux équipes')]
    public function testTheSameCaptainDoesNotLeadTwoTeams(): void
    {
        $this->forms('Alice', 'Alice', 'Chloé');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'capitaine de deux équipes');
        self::assertSame([], $this->allTeams());
    }

    #[TestDox('Affecter un joueur le met dans l\'équipe, et le sort des restants')]
    public function testAssigningAPlayerPutsThemInTheTeamAndOutOfTheRest(): void
    {
        $this->forms('Alice', 'Bob', 'Chloé');
        $this->assigns('Eva', 'Équipe Alice');

        self::assertResponseRedirects($this->teams());
        self::assertSame('Équipe Alice', $this->teamOf('Eva'));

        $this->client->request('GET', $this->teams());
        self::assertSelectorTextContains('.desk-stat', '3 joueurs encore sans équipe');
    }

    #[TestDox('Réaffecter un joueur le déplace, sans qu\'il faille le retirer d\'abord')]
    public function testReassigningAPlayerMovesThemWithoutHavingToRemoveThemFirst(): void
    {
        $this->forms('Alice', 'Bob', 'Chloé');
        $this->assigns('Eva', 'Équipe Alice');
        $this->assigns('Eva', 'Équipe Bob');

        self::assertResponseRedirects($this->teams());
        self::assertSame('Équipe Bob', $this->teamOf('Eva'));
    }

    #[TestDox('Un joueur peut ressortir de toute équipe')]
    public function testAPlayerCanLeaveEveryTeam(): void
    {
        $this->forms('Alice', 'Bob', 'Chloé');
        $this->assigns('Eva', 'Équipe Alice');
        $this->assigns('Eva', null);

        self::assertResponseRedirects($this->teams());
        self::assertNull($this->teamOf('Eva'));
    }

    #[TestDox("Un capitaine qui ne s'est pas réveillé se sort de son équipe")]
    public function testACaptainWhoDidNotWakeUpIsTakenOutOfTheirTeam(): void
    {
        $this->forms('Alice', 'Bob', 'Chloé');
        $this->assigns('Alice', null);

        self::assertResponseRedirects($this->teams());
        self::assertNull($this->teamOf('Alice'));

        // L'équipe garde son nom : la salle a appris « l'équipe d'Alice » la
        // veille, et changer de capitaine est un geste que le MVP n'a pas.
        self::assertSame('Équipe Alice', $this->allTeams()[0]->getName());
    }

    #[TestDox('Un capitaine ne passe pas dans une autre équipe : touché, il ne se propose que vers la sortie, et le serveur refuse le reste')]
    public function testACaptainDoesNotMoveToAnotherTeam(): void
    {
        $this->forms('Alice', 'Bob', 'Chloé');

        $crawler = $this->client->request('GET', $this->teams());
        $chip = $this->chip($crawler, 'Alice');
        self::assertSame('cap.', \trim($chip->filter('.compose-chip__tag')->text()));

        $crawler = $this->client->click($chip->link());
        self::assertSame(['Placer Alice ici — Sans équipe'], $crawler->filter('.compose-card__target')->each(
            static fn (Crawler $target): string => \trim($target->text()),
        ));

        // Un envoi forgé n'y arrive pas non plus.
        $values = $crawler->selectButton('Placer Alice ici — Sans équipe')->form()->getPhpValues();
        $this->client->request('POST', $this->teams().'/assign', ['team' => $this->team('Équipe Bob')->getId()->toRfc4122()] + $values);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'un capitaine ne passe pas dans une autre équipe');
        self::assertSame('Équipe Alice', $this->teamOf('Alice'));

        // Sorti, il revient dans la sienne, pas ailleurs.
        $this->assigns('Alice', null);
        $this->assigns('Alice', 'Équipe Alice');

        self::assertSame('Équipe Alice', $this->teamOf('Alice'));
    }

    #[TestDox('Un formulaire sans jeton valide ne forme aucune équipe')]
    public function testAFormWithoutAValidTokenFormsNoTeam(): void
    {
        $this->client->request('POST', $this->teams().'/create', ['_csrf_token' => 'au-hasard']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'a expiré');
        self::assertSame([], $this->allTeams());
    }

    #[TestDox('Un joueur étranger à la partie ne s\'affecte pas')]
    public function testAPlayerFromOutsideTheEventIsNotAssigned(): void
    {
        $this->forms('Alice', 'Bob', 'Chloé');

        $this->client->request('POST', $this->teams().'/assign', [
            '_csrf_token' => $this->token(),
            'participant' => '0192c3a4-0000-7000-8000-000000000000',
            'team' => $this->team('Équipe Alice')->getId()->toRfc4122(),
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'pas dans cette partie');
    }

    #[TestDox('Une équipe qui n\'existe pas ne reçoit personne')]
    public function testATeamThatDoesNotExistReceivesNobody(): void
    {
        $this->forms('Alice', 'Bob', 'Chloé');

        $this->client->request('POST', $this->teams().'/assign', [
            '_csrf_token' => $this->token(),
            'participant' => $this->participant('Eva')->getId()->toRfc4122(),
            'team' => '0192c3a4-0000-7000-8000-000000000000',
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'Cette équipe n\'existe pas');
        self::assertNull($this->teamOf('Eva'));
    }

    #[TestDox('Une fois les équipes posées, l\'écran ne repropose plus de capitaines')]
    public function testOnceTheTeamsAreSetTheScreenNoLongerProposesCaptains(): void
    {
        $this->forms('Alice', 'Bob', 'Chloé');

        $crawler = $this->client->request('GET', $this->teams());

        self::assertCount(0, $crawler->filter('select[name="captains[]"]'));
        self::assertSelectorTextContains('.card__eyebrow', 'La composition');
    }

    #[TestDox('« Répartir au hasard » rend à son équipe un capitaine qui en était sorti, et place les autres')]
    public function testSpreadingPutsACaptainBackInTheirOwnTeam(): void
    {
        $this->forms('Alice', 'Bob', 'Chloé');
        $this->assigns('Alice', null);
        self::assertNull($this->teamOf('Alice'));

        $this->client->request('GET', $this->teams());
        $this->client->submitForm('Répartir au hasard');

        self::assertResponseRedirects($this->teams());
        self::assertSame('Équipe Alice', $this->teamOf('Alice'));
        self::assertNotNull($this->teamOf('Eva'));
    }

    #[TestDox("L'écran montre l'effectif de chaque équipe, capitaine compris")]
    public function testTheScreenShowsTheHeadcountOfEachTeam(): void
    {
        $this->forms('Alice', 'Bob', 'Chloé');
        $this->assigns('Eva', 'Équipe Alice');

        $crawler = $this->client->request('GET', $this->teams());
        $effectifs = $crawler->filter('.compose-card:not(.compose-card--none) .compose-card__count')->each(static fn ($row): string => \preg_replace('/\s+/u', ' ', \trim($row->text())) ?? '');

        // Le capitaine compte dans son propre effectif : MVP-21 crédite
        // « chaque membre » du vainqueur, et il est du nombre.
        self::assertSame('2 joueurs', $effectifs[0]);
        self::assertSame('1 joueur · il lui en faut 2', $effectifs[1]);
        self::assertSame('cap.', \trim($this->cardOf($crawler, 'Équipe Alice')->filter('.compose-chip__tag')->text()));
        self::assertSame('cap.', \trim($this->cardOf($crawler, 'Équipe Bob')->filter('.compose-chip__tag')->text()));

        // Le minimum de l'organisateur ne se refuse plus une fois les équipes
        // posées : il se signale, équipe par équipe (#137).
    }

    #[TestDox('Un envoi sans capitaine du tout est refusé, et ne forme rien')]
    public function testFormingWithoutAnyCaptainIsRefused(): void
    {
        // Le formulaire pose des cases obligatoires : un envoi vide ne peut
        // venir que d'ailleurs. C'est le serveur qui compte, pas le navigateur.
        $this->client->request('POST', $this->teams().'/create', ['_csrf_token' => $this->token()]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'Il faut au moins 2 capitaines');
        self::assertSame([], $this->allTeams());
    }

    #[TestDox("Un refus rend au commissaire les capitaines qu'il avait choisis")]
    public function testARefusalGivesTheCommissionerBackTheCaptainsTheyChose(): void
    {
        // Alice deux fois : le refus porte sur une seule case, et reprendre
        // les trois autres ferait tout retaper devant la salle.
        $this->forms('Alice', 'Alice', 'Malo');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(
            ['Alice', 'Alice', 'Malo'],
            $this->selectedCaptains(),
        );
    }

    #[TestDox('Un refus rend aussi la taille que le commissaire avait réglée')]
    public function testARefusalAlsoGivesBackTheSizeTheCommissionerHadSet(): void
    {
        // Il a choisi des équipes de deux, donc trois cases, et s'est trompé
        // sur l'une d'elles. Lui rendre les deux cases de la taille du fichier
        // effacerait son réglage en même temps que sa faute.
        $this->forms('Alice', 'Alice', 'Chloé');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertCount(3, $this->client->getCrawler()->filter('select[name="captains[]"]'));

        $size = $this->client->getCrawler()->filter('input[name="size"]')->attr('value');
        self::assertSame('2', $size);
    }

    #[TestDox("Sans refus, l'écran propose les premiers du classement")]
    public function testWithoutARefusalTheScreenProposesTheTopRankedCaptains(): void
    {
        $this->ranks('Malo', 'Eva', 'David', 'Chloé', 'Bob', 'Alice');

        $this->client->request('GET', $this->teams().'?size=2');

        self::assertSame(['Malo', 'Eva', 'David'], $this->selectedCaptains());
    }

    #[TestDox("Le classement donne l'ordre, mais c'est le roster qui donne la population")]
    public function testTheRankingGivesTheOrderAndTheRosterGivesThePopulation(): void
    {
        $this->joins('Sonia', role: 'spectator');
        $this->takesTheDesk();

        // Eva partira forfait, Sonia n'a jamais joué : ni l'une ni l'autre ne
        // mène une équipe, et le suivant remonte capitaine plutôt que de
        // laisser un trou.
        $this->ranks('Malo', 'Eva', 'David', 'Chloé', 'Bob', 'Alice');
        self::getContainer()->get(WithdrawParticipant::class)($this->participant('Eva'));

        // Un forfait de moins dans l'effectif, et la salle compte sept têtes
        // dont six joueurs : trois équipes de deux.
        $this->client->request('GET', $this->teams().'?size=2');

        self::assertSame(['Malo', 'David', 'Chloé'], $this->selectedCaptains());
    }

    #[TestDox("Une spectatrice n'entre dans aucune équipe")]
    public function testASpectatorEntersNoTeam(): void
    {
        $this->joins('Sonia', role: 'spectator');
        $this->takesTheDesk();
        $this->forms('Alice', 'Bob', 'Chloé');

        // « Un spectateur parie et vote, mais ne joue pas. » Sa ligne n'est pas
        // sur l'écran, et l'envoi forgé qui la contournerait est refusé.
        $crawler = $this->client->request('GET', $this->teams());
        self::assertNotContains('🦊 Sonia', $crawler->filter('.row__nickname')->each(static fn ($row): string => $row->text()));

        $this->client->request('POST', $this->teams().'/assign', [
            '_csrf_token' => $this->token(),
            'participant' => $this->participant('Sonia')->getId()->toRfc4122(),
            'team' => $this->team('Équipe Alice')->getId()->toRfc4122(),
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertNull($this->teamOf('Sonia'));
    }

    #[TestDox('Un jeton expiré ne reprend pas non plus les capitaines choisis')]
    public function testAnExpiredTokenDoesNotTakeBackTheChosenCaptainsEither(): void
    {
        $this->client->request('POST', $this->teams().'/create', [
            '_csrf_token' => 'au-hasard',
            'captains' => \array_map(
                fn (string $nickname): string => $this->participant($nickname)->getId()->toRfc4122(),
                ['Malo', 'Eva', 'Bob'],
            ),
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'a expiré');
        self::assertSame(['Malo', 'Eva', 'Bob'], $this->selectedCaptains());
    }

    #[TestDox('Une case de capitaine laissée vide se dit « il en manque »')]
    public function testAnEmptyCaptainSlotSaysOneIsMissing(): void
    {
        $this->client->request('POST', $this->teams().'/create', [
            '_csrf_token' => $this->token(),
            'captains' => [$this->participant('Alice')->getId()->toRfc4122(), '', ''],
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'tu en as désigné 1');
        self::assertSame([], $this->allTeams());
    }

    #[TestDox('Un membre déclaré forfait reste sortable de son équipe')]
    public function testAMemberDeclaredForfeitCanStillBeTakenOutOfTheirTeam(): void
    {
        $this->forms('Alice', 'Bob', 'Chloé');
        $this->assigns('Eva', 'Équipe Alice');

        self::getContainer()->get(WithdrawParticipant::class)($this->participant('Eva'));

        // Le mur la montre encore dans sa colonne, et l'effectif la compte
        // encore : le desk doit donc encore pouvoir l'en sortir. Filtrée sur
        // les seuls actifs, sa ligne disparaissait et elle devenait inamovible.
        $this->assigns('Eva', null);

        self::assertResponseRedirects($this->teams());
        self::assertNull($this->teamOf('Eva'));
    }

    #[TestDox("Un forfait qu'aucune équipe ne tient ne revient pas dans la liste")]
    public function testAForfeitNobodyPickedDoesNotComeBackToTheList(): void
    {
        $this->forms('Alice', 'Bob', 'Chloé');

        self::getContainer()->get(WithdrawParticipant::class)($this->participant('Eva'));

        $crawler = $this->client->request('GET', $this->teams());
        $names = $crawler->filter('.row__nickname')->each(static fn ($row): string => $row->text());

        self::assertNotContains('🦊 Eva', $names);
    }

    #[TestDox("Un formulaire d'affectation sans jeton valide n'affecte personne")]
    public function testAnAssignmentWithoutAValidTokenAssignsNobody(): void
    {
        $this->forms('Alice', 'Bob', 'Chloé');

        $this->client->request('POST', $this->teams().'/assign', [
            '_csrf_token' => 'au-hasard',
            'participant' => $this->participant('Eva')->getId()->toRfc4122(),
            'team' => $this->team('Équipe Alice')->getId()->toRfc4122(),
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'a expiré');
        self::assertNull($this->teamOf('Eva'));
    }

    #[TestDox('Une fois les équipes posées, un lien mène aux tours du dimanche, et rien ne se génère ici')]
    public function testOnceTheTeamsArePosedALinkLeadsToTheSundayRoundsAndNothingIsGeneratedHere(): void
    {
        $this->forms('Alice', 'Bob', 'Chloé');

        $this->client->request('GET', $this->teams());

        // Les matchs naissent tour par tour, dans la section Les tours, une
        // fois le dimanche ouvert (#148). Plus de bouton de rattrapage.
        self::assertSelectorExists('a:contains("Générer les tours du dimanche, dans Les tours ›")');
        self::assertSelectorNotExists('button:contains("Générer les matchs")');
    }

    #[TestDox('Créer une équipe nommée la pose sans capitaine, au rang suivant')]
    public function testCreatingANamedTeamPosesItWithoutACaptainAtTheNextRank(): void
    {
        $this->names('Les Rennes Furieux');
        $this->names('Les Lutins');

        self::assertSame(
            [['Les Rennes Furieux', 1, null], ['Les Lutins', 2, null]],
            \array_map(
                static fn (Team $team): array => [$team->getName(), $team->getSeed(), $team->getCaptainId()],
                $this->allTeams(),
            ),
        );
    }

    #[TestDox('Le nom d\'une équipe se nettoie de ses espaces')]
    public function testTheNameOfATeamIsTrimmed(): void
    {
        $this->names('   Les Pingouins  ');

        self::assertSame('Les Pingouins', $this->allTeams()[0]->getName());
    }

    #[TestDox('Une équipe sans nom est refusée, et rien ne se crée')]
    public function testATeamWithoutANameIsRefused(): void
    {
        $this->names('   ');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'Donne un nom à l\'équipe.');
        self::assertSame([], $this->allTeams());
    }

    #[TestDox('Un nom déjà pris est refusé, majuscules comprises')]
    public function testANameAlreadyTakenIsRefusedWhateverTheCase(): void
    {
        $this->names('Les Lutins');
        $this->names('LES LUTINS');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'Une équipe s\'appelle déjà « Les Lutins ».');
        self::assertCount(1, $this->allTeams());
    }

    #[TestDox('Un nom trop long est refusé')]
    public function testANameTooLongIsRefused(): void
    {
        $this->names(\str_repeat('a', 61));

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', '60 caractères au plus');
        self::assertSame([], $this->allTeams());
    }

    #[TestDox('Dans une équipe nommée, tout joueur se place, se déplace et ressort')]
    public function testInANamedTeamAnyPlayerIsPlacedMovedAndTakenOut(): void
    {
        $this->names('Les Rennes Furieux');
        $this->names('Les Lutins');

        $this->assigns('Alice', 'Les Rennes Furieux');
        self::assertSame('Les Rennes Furieux', $this->teamOf('Alice'));

        $this->assigns('Alice', 'Les Lutins');
        self::assertSame('Les Lutins', $this->teamOf('Alice'));

        $this->assigns('Alice', null);
        self::assertNull($this->teamOf('Alice'));
    }

    #[TestDox('Une équipe nommée ne montre aucune mention de capitaine')]
    public function testANamedTeamShowsNoCaptainMention(): void
    {
        $this->names('Les Lutins');
        $this->assigns('Alice', 'Les Lutins');

        $this->client->request('GET', $this->teams());

        self::assertSelectorNotExists('.compose-chip__tag');
        self::assertSelectorTextContains('.compose', 'Les Lutins');
    }

    #[TestDox('On ajoute encore une équipe nommée après avoir formé les équipes des capitaines')]
    public function testANamedTeamCanStillBeAddedOnceTheCaptainsTeamsAreFormed(): void
    {
        $this->forms('Alice', 'Bob', 'Chloé');
        $this->names('Les Retardataires');

        self::assertSame(4, $this->team('Les Retardataires')->getSeed());
    }

    #[TestDox('Une fois le premier tour d\'équipes publié, plus d\'équipe nouvelle')]
    public function testOnceTheFirstTeamRoundIsPublishedNoNewTeam(): void
    {
        $this->names('Les Rennes Furieux');
        $this->names('Les Lutins');
        $this->assigns('Alice', 'Les Rennes Furieux');
        $this->assigns('Bob', 'Les Lutins');

        $event = $this->event();
        $phases = self::getContainer()->get(ChangePhase::class);

        while (PhaseKind::TeamMatches !== $event->getActivePhase()?->getKind()) {
            $phases->next($event);
        }

        self::publishTeamRounds($event);

        $this->client->request('GET', $this->teams());
        self::assertSelectorNotExists('button:contains("Créer l\'équipe")');

        $this->client->request('POST', $this->teams().'/name', [
            '_csrf_token' => $this->token(),
            'name' => 'Les Retardataires',
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'Le premier tour d\'équipes est publié : les équipes ne changent plus de nombre.');
        self::assertCount(2, $this->allTeams());
    }

    #[TestDox('La deuxième équipe nommée fait naître les équipes : le mur passe sur elles')]
    public function testTheSecondNamedTeamBringsTheWallToTheTeams(): void
    {
        $this->names('Les Rennes Furieux');
        self::assertNotSame(MasterView::Draft, $this->event()->getMasterView());

        $this->names('Les Lutins');
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertSame(MasterView::Draft, $this->event()->getMasterView());
    }

    #[TestDox('Le téléphone d\'un joueur nomme son équipe telle quelle, sans « Équipe » devant')]
    public function testThePhoneNamesTheTeamAsItIs(): void
    {
        $this->names('Les Lutins');

        // Zoé entre : le navigateur devient son téléphone. Le desk la place.
        $this->joins('Zoé');
        $lutins = $this->team('Les Lutins');
        self::getContainer()->get(ComposeTeams::class)->assign($this->event(), $this->participant('Zoé'), $lutins);

        $this->client->request('GET', '/e/'.$this->code.'/me');

        self::assertSelectorTextContains('.identity__role', 'Les Lutins');
        self::assertSelectorTextNotContains('.identity__role', 'Équipe Les Lutins');
    }

    #[TestDox('Un formulaire de nom sans jeton valide ne crée aucune équipe')]
    public function testANamingFormWithoutAValidTokenCreatesNoTeam(): void
    {
        $this->client->request('POST', $this->teams().'/name', [
            '_csrf_token' => 'périmé',
            'name' => 'Les Lutins',
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([], $this->allTeams());
    }

    /** Le geste du desk : il tape le nom d'une équipe et la crée. */
    private function names(string $name): void
    {
        $this->client->request('GET', $this->teams());
        $this->client->submitForm('Créer l\'équipe', ['name' => $name]);

        if ($this->client->getResponse()->isRedirect()) {
            $this->client->followRedirect();
        }
    }

    /**
     * Le pseudo sélectionné dans chaque case de capitaine, ou `null` quand la
     * case est vide.
     *
     * @return list<?string>
     */
    private function selectedCaptains(): array
    {
        return $this->client->getCrawler()->filter('select[name="captains[]"]')->each(
            static function ($select): ?string {
                $selected = $select->filter('option[selected]');

                return 0 === $selected->count() ? null : \trim(\mb_substr($selected->first()->text(), 2));
            },
        );
    }

    /**
     * Poser un classement individuel, du premier au dernier.
     *
     * On écrit l'instantané que le lecteur relit, plutôt que de jouer six
     * duels : ce qui est sous le test ici, c'est le pré-remplissage, pas le
     * calcul du classement — `RankingTest` s'en charge.
     */
    private function ranks(string ...$nicknames): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $rank = 1;

        foreach ($nicknames as $nickname) {
            $snapshot = new RankingSnapshot($this->event(), $this->participant($nickname));
            $snapshot->record(new RankingRow(
                $this->participant($nickname)->getId()->toRfc4122(),
                $rank,
                100 - $rank,
                0, 0, 0, 0, 0,
            ));
            $entityManager->persist($snapshot);
            ++$rank;
        }

        $entityManager->flush();
        $entityManager->clear();
    }

    /**
     * Le geste du commissaire : il choisit la taille, corrige les capitaines
     * proposés et valide.
     *
     * Sept joueurs en équipes de deux donnent **trois** équipes : c'est le
     * plafond de l'effectif, une équipe ne pouvant pas descendre sous deux
     * joueurs (#137).
     */
    private function forms(string ...$captains): void
    {
        $this->client->request('GET', $this->teams().'?size=2');

        $this->client->submitForm('Former les 3 équipes', [
            'captains' => \array_map(
                fn (string $nickname): string => $this->participant($nickname)->getId()->toRfc4122(),
                $captains,
            ),
        ]);
    }

    /**
     * Le geste suivant, en deux touches (#295) : le joueur, puis la carte où
     * il va, ou « Sans équipe » pour l'en sortir.
     */
    private function assigns(string $nickname, ?string $team): void
    {
        $crawler = $this->client->click($this->chip($this->client->request('GET', $this->teams()), $nickname)->link());

        $this->client->submit($crawler->selectButton(\sprintf('Placer %s ici — %s', $nickname, $team ?? 'Sans équipe'))->form());
    }

    /** La carte de cette équipe, sur l'écran des équipes. */
    private function cardOf(Crawler $crawler, string $team): Crawler
    {
        $card = $crawler->filter('.compose-card')->reduce(static fn (Crawler $card): bool => \trim($card->filter('.compose-card__name')->text()) === $team);
        self::assertCount(1, $card, \sprintf('Pas de carte « %s ».', $team));

        return $card;
    }

    /** La puce de ce joueur, sur l'écran des équipes. */
    private function chip(Crawler $crawler, string $nickname): Crawler
    {
        $chip = $crawler->filter('a.compose-chip')->reduce(static fn (Crawler $chip): bool => \trim($chip->filter('.compose-chip__name')->text()) === $nickname);
        self::assertCount(1, $chip, \sprintf('%s n\'a pas de puce à toucher.', $nickname));

        return $chip;
    }

    /** Le nom de l'équipe d'un joueur, relu en base, ou `null` s'il n'en a pas. */
    private function teamOf(string $nickname): ?string
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $member = self::getContainer()->get(TeamMemberRepository::class)
            ->of($this->event(), $this->participant($nickname));

        return $member?->getTeam()->getName();
    }

    /** @return list<Team> */
    private function allTeams(): array
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return self::getContainer()->get(TeamRepository::class)->ofEvent($this->event());
    }

    private function team(string $name): Team
    {
        foreach ($this->allTeams() as $team) {
            if ($team->getName() === $name) {
                return $team;
            }
        }

        self::fail(\sprintf('L\'équipe « %s » n\'existe pas.', $name));
    }

    /**
     * Le jeton que la page vient de rendre. On le lit sur l'écran plutôt que
     * dans le gestionnaire : c'est celui que le navigateur du commissaire
     * renverrait, et il exige la session que le desk a ouverte.
     */
    private function token(): string
    {
        $value = $this->client->request('GET', $this->teams())
            ->filter('input[name="_csrf_token"]')->first()->attr('value');
        self::assertIsString($value);

        return $value;
    }

    private function teams(): string
    {
        return '/e/'.$this->code.'/desk/teams';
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
