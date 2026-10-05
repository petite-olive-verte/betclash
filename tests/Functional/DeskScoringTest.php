<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\MasterView;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\ProjectScreen;
use App\Module\Duels\Domain\DuelStatus;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Repository\DuelRepository;
use App\Shared\Realtime\Topic;
use App\Tests\Support\Avatars;
use App\Tests\Support\SpyHub;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Le desk du greffier, côté écran (MVP-14, artboards « Desk · Liste greffier »,
 * « Desk · Saisie duel », « Desk · Confirmation », « Desk · Conflit »).
 *
 * Ce que les règles du duel refusent a ses tests ailleurs (`DuelTest`), et la
 * chaîne jetons/marché aussi (`RecordLegTest`) : ici, ce sont les gestes du
 * pouce qu'on regarde — taper, confirmer, se tromper, reprendre.
 */
final class DeskScoringTest extends WebTestCase
{
    use StartsTheGame;

    private const string PASSWORD = 'change-moi';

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

        foreach (['Alice', 'Bob', 'Chloé'] as $nickname) {
            $this->joins($nickname);
            $this->client->getCookieJar()->clear();
        }

        // Le téléphone qui reste en main est celui du greffier.
        $this->joins('David');

        // La salle est au complet : le commissaire lance la partie, sans quoi
        // il n'y a ni tour ni duel à saisir (MVP-19b, #96).
        self::startTheGameOf($this->code);

        $this->takesTheDesk();
        $this->publishes();
    }

    #[TestDox('Un joueur sans le mot de passe est renvoyé au mot de passe')]
    public function testAPlayerWithoutThePasswordIsSentBackToThePassword(): void
    {
        $this->client->getCookieJar()->clear();
        $this->joins('Émile');

        $this->client->request('GET', '/e/'.$this->code.'/desk/scoring');

        self::assertResponseRedirects('/e/'.$this->code.'/staff');
    }

    #[TestDox('Les duels portent le titre de leur partie, et mènent aux matchs par un lien de tête')]
    public function testTheDuelsCarryTheirPartTitleAndLeadToTheMatches(): void
    {
        $crawler = $this->client->request('GET', '/e/'.$this->code.'/desk/scoring');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.header__title', 'Les duels');
        self::assertSelectorTextContains('.desk-part', 'Duel 1v1');

        $link = $crawler->filter('a.desk-part__other');
        self::assertStringContainsString('Duel équipes', $link->text());
        self::assertSame('/e/'.$this->code.'/desk/matches', $link->attr('href'));
    }

    #[TestDox("La liste range les duels dans l'ordre de passage, à saisir en premier")]
    public function testTheListSortsDuelsInPlayingOrderToDoFirst(): void
    {
        $crawler = $this->client->request('GET', '/e/'.$this->code.'/desk/scoring');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.header__meta', '2 à saisir · 0 en cours');
        self::assertCount(2, $crawler->filter('.row--tap'));
        // L'état porte son glyphe, suivi de son mot (#149).
        self::assertSelectorTextContains('.row__state', 'À venir');

        // Un tour = un jeu, et ses duels s'enchaînent : ce que le greffier lit,
        // c'est le rang du duel dans la file, et le jeu du tour à côté.
        foreach ($crawler->filter('.row__role--under') as $meta) {
            self::assertMatchesRegularExpression('/Tour 1 · passage \d+ · .+/u', \trim($meta->textContent));
        }
    }

    #[TestDox("L'onglet « en cours » est vide tant que rien n'a démarré")]
    public function testTheRunningTabIsEmptyUntilSomethingHasStarted(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/desk/scoring?tab=running');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.list__empty', 'Rien dans cet onglet');
    }

    #[TestDox('Une manche pour un joueur avance le score, sans confirmation')]
    public function testALegForAPlayerMovesTheScoreWithoutConfirmation(): void
    {
        $duel = $this->firstDuel();

        $this->client->request('GET', $this->sheet($duel));
        $this->client->submitForm('Manche pour '.$duel->getParticipantA()->getNickname());

        self::assertResponseRedirects($this->sheet($duel));
        $this->client->followRedirect();

        self::assertSelectorTextContains('.tally__score', '1 – 0');
        self::assertSelectorExists('button:contains("Annuler la dernière manche")');
        self::assertSame(DuelStatus::Running, $this->reload($duel)->getStatus());
    }

    #[TestDox('La manche décisive passe par un écran de confirmation')]
    public function testTheDecidingLegGoesThroughAConfirmationScreen(): void
    {
        $duel = $this->firstDuel();
        $alice = $duel->getParticipantA()->getNickname();

        // L'édition se joue en 3 manches gagnantes (#134) : les deux premières
        // passent sans confirmation, la troisième est celle qui engage.
        $this->taps($duel, $alice);
        $this->taps($duel, $alice);

        $this->client->request('GET', $this->sheet($duel));
        $this->client->clickLink('Manche pour '.$alice);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.verdict__who', $alice.' gagne');
        self::assertSelectorTextContains('.verdict__score', '3 – 0');
        // Le barème de l'édition : 3–0 vaut 4 points, et le terrain 10 jetons.
        self::assertSelectorTextContains('.verdict__meta', '+4 pts');
        self::assertSelectorTextContains('.verdict__meta', '+10 jetons');

        // Rien n'est encore écrit : la confirmation n'a pas été donnée.
        self::assertSame(2, $this->reload($duel)->getScoreA());
    }

    #[TestDox("La confirmation d'un duel joker n'annonce ni point ni jeton au camp qui le tient")]
    public function testTheConfirmationOfAJokerDuelAnnouncesNoPointAndNoTokenForTheHolder(): void
    {
        $duel = $this->aJokerDuel();

        $holder = $duel->getJoker();
        self::assertInstanceOf(Participant::class, $holder);

        // Le porteur du joker mène 2–0 et s'apprête à gagner. L'écran de
        // confirmation annonce ce que la saisie va écrire : pour lui, rien
        // (#135, ADR-027 items 4 et 6).
        $this->taps($duel, $holder->getNickname());
        $this->taps($duel, $holder->getNickname());

        $this->client->request('GET', $this->sheet($duel));
        $this->client->clickLink('Manche pour '.$holder->getNickname().' (joker)');

        self::assertResponseIsSuccessful();

        $meta = $this->client->getCrawler()->filter('.verdict__meta')->text();

        self::assertStringContainsString($holder->getNickname().' (joker) +0 pt', $meta);
        self::assertStringNotContainsString('jetons', $meta);
    }

    #[TestDox('Un duel mené à 3–2 se règle à la cinquième manche, et pas avant')]
    public function testADuelTakenToThreeTwoSettlesOnTheFifthLegAndNotBefore(): void
    {
        $duel = $this->firstDuel();
        $alice = $duel->getParticipantA()->getNickname();
        $bob = $duel->getParticipantB()?->getNickname() ?? '';

        // Quatre manches, deux partout : en 2 manches gagnantes ce duel serait
        // réglé depuis longtemps.
        foreach ([$alice, $bob, $alice, $bob] as $leg) {
            $this->taps($duel, $leg);
        }

        $running = $this->reload($duel);
        self::assertSame(DuelStatus::Running, $running->getStatus());
        self::assertSame([2, 2], [$running->getScoreA(), $running->getScoreB()]);

        $this->client->request('GET', $this->sheet($duel));
        $this->client->clickLink('Manche pour '.$alice);

        self::assertSelectorTextContains('.verdict__score', '3 – 2');
        // 3–2 paie comme 3–1 : 3 points au vainqueur, 1 au perdant.
        self::assertSelectorTextContains('.verdict__meta', $alice.' +3 pts');
        self::assertSelectorTextContains('.verdict__meta', $bob.' +1 pt');

        $this->client->submitForm('Confirmer le résultat');
        $this->client->followRedirect();

        $settled = $this->reload($duel);

        self::assertSame(DuelStatus::Settled, $settled->getStatus());
        self::assertSame([3, 2], [$settled->getScoreA(), $settled->getScoreB()]);
        self::assertSame([3, 1], [$settled->getPointsA(), $settled->getPointsB()]);
    }

    #[TestDox('Une sixième manche est refusée, le duel étant joué')]
    public function testASixthLegIsRefusedTheDuelHavingBeenPlayed(): void
    {
        $duel = $this->firstDuel();
        $alice = $duel->getParticipantA()->getNickname();
        $bob = $duel->getParticipantB()?->getNickname() ?? '';

        foreach ([$alice, $bob, $alice, $bob] as $leg) {
            $this->taps($duel, $leg);
        }

        // Le jeton se prend tant que l'écran porte un formulaire : réglé, il
        // n'en a plus.
        $this->client->request('GET', $this->sheet($duel));
        $token = $this->token();
        $version = $this->reload($duel)->getVersion();

        $this->taps($duel, $alice, deciding: true);

        $this->client->request('POST', $this->sheet($duel).'/leg', [
            '_csrf_token' => $token,
            'winner' => $duel->getParticipantA()->getId()->toRfc4122(),
            'version' => $version + 1,
        ]);

        // La cinquième manche a réglé le duel : la sixième se heurte à l'état,
        // avant même d'avoir à se heurter au score.
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorExists('.field__error .icon--lock');
        self::assertSelectorTextContains('.field__error', 'ne prend pas de manche');

        $refused = $this->reload($duel);
        self::assertSame([3, 2], [$refused->getScoreA(), $refused->getScoreB()]);
    }

    #[TestDox('Confirmer règle le duel et affiche le verdict')]
    public function testConfirmingSettlesTheDuelAndShowsTheVerdict(): void
    {
        $duel = $this->firstDuel();
        $alice = $duel->getParticipantA()->getNickname();

        $this->taps($duel, $alice);
        $this->taps($duel, $alice);
        $this->client->request('GET', $this->sheet($duel));
        $this->client->clickLink('Manche pour '.$alice);
        $this->client->submitForm('Confirmer le résultat');

        self::assertResponseRedirects($this->sheet($duel));
        $this->client->followRedirect();

        self::assertSelectorTextContains('.card__title', $alice.' gagne');
        self::assertSelectorTextContains('.card__text', 'Le marché est réglé');

        $settled = $this->reload($duel);

        self::assertSame(DuelStatus::Settled, $settled->getStatus());
        self::assertSame(4, $settled->getPointsA());
        self::assertSame(0, $settled->getPointsB());
    }

    #[TestDox('Annuler la dernière manche la retire du score')]
    public function testUndoingTheLastLegTakesItOffTheScore(): void
    {
        $duel = $this->firstDuel();

        $this->taps($duel, $duel->getParticipantA()->getNickname());

        $this->client->request('GET', $this->sheet($duel));
        $this->client->submitForm('Annuler la dernière manche');
        $this->client->followRedirect();

        self::assertSelectorTextContains('.tally__score', '0 – 0');
        self::assertSelectorNotExists('button:contains("Annuler la dernière manche")');
        self::assertSame(0, $this->reload($duel)->getScoreA());
    }

    #[TestDox('Un duel réglé ne se reprend pas manche par manche')]
    public function testASettledDuelIsNotUndoneLegByLeg(): void
    {
        $duel = $this->firstDuel();
        $alice = $duel->getParticipantA()->getNickname();

        $this->taps($duel, $alice);
        $this->taps($duel, $alice);

        // Le jeton se prend tant que l'écran porte encore un formulaire : une
        // fois le duel réglé, il n'en a plus un seul — c'est déjà la première
        // barrière, celle qu'on voit.
        $this->client->request('GET', $this->sheet($duel));
        $token = $this->token();

        $this->taps($duel, $alice, deciding: true);

        self::assertSelectorNotExists('button:contains("Annuler la dernière manche")');

        $this->client->request('POST', $this->sheet($duel).'/undo', ['_csrf_token' => $token]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'pas de manche à reprendre');
    }

    #[TestDox("Un second greffier arrive sur l'écran de conflit, sans rien écrire")]
    public function testASecondScorerLandsOnTheConflictScreenWithoutWritingAnything(): void
    {
        $duel = $this->firstDuel();

        // Le premier greffier a ouvert l'écran, donc lu la version 1.
        $this->client->request('GET', $this->sheet($duel));
        $stale = $this->token();

        // Le second saisit pendant ce temps.
        $this->taps($duel, $duel->getParticipantA()->getNickname());

        $bob = $duel->getParticipantB();
        self::assertNotNull($bob);

        // Le premier appuie sur son écran resté ouvert.
        $this->client->request('POST', $this->sheet($duel).'/leg', [
            '_csrf_token' => $stale,
            'winner' => $bob->getId()->toRfc4122(),
            'version' => 1,
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSelectorTextContains('.card__title', 'a bougé pendant que tu regardais');
        self::assertSelectorTextContains('.card__text', "Ton appui n'a rien écrit");

        $unchanged = $this->reload($duel);

        self::assertSame(1, $unchanged->getScoreA());
        self::assertSame(0, $unchanged->getScoreB());
    }

    #[TestDox("Une manche pour quelqu'un qui ne joue pas ce duel est refusée")]
    public function testALegForSomeoneWhoIsNotPlayingThisDuelIsRefused(): void
    {
        $duel = $this->firstDuel();
        $other = $this->duels()[1];

        $this->client->request('GET', $this->sheet($duel));

        $this->client->request('POST', $this->sheet($duel).'/leg', [
            '_csrf_token' => $this->token(),
            'winner' => $other->getParticipantA()->getId()->toRfc4122(),
            'version' => $duel->getVersion(),
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'ne joue pas ce duel');
        self::assertSame(0, $this->reload($duel)->getScoreA());
    }

    #[TestDox('« Duel suivant » rend le mur à la file, et ramène à la liste')]
    public function testNextDuelGivesTheWallBackToTheQueueAndLeadsBackToTheList(): void
    {
        $duel = $this->firstDuel();
        $this->settles($duel);

        self::assertTrue($this->event()->isFocusedOnDuel($duel->getId()));

        $this->client->request('GET', $this->sheet($duel));
        $this->client->submitForm('Duel suivant');

        self::assertResponseRedirects('/e/'.$this->code.'/desk/scoring');
        self::assertNull($this->event()->getMasterFocusDuelId());
    }

    #[TestDox('Un second appui sur « Duel suivant » ne fait rien de plus')]
    public function testASecondPressOnNextDuelDoesNothingMore(): void
    {
        $duel = $this->firstDuel();
        $this->settles($duel);

        $this->pressesNext($duel);

        // « Rien de plus » se lit sur le hub : le premier appui a relâché et
        // annoncé, le second ne doit plus rien annoncer. Sans cette observation,
        // le test passerait même si le geste n'était pas ciblé, l'accroche étant
        // nulle dans les deux cas.
        SpyHub::forget();

        $this->pressesNext($duel);

        self::assertResponseRedirects('/e/'.$this->code.'/desk/scoring');
        self::assertNull($this->event()->getMasterFocusDuelId());
        self::assertSame([], SpyHub::on(Topic::state($this->event()->getId())));
    }

    #[TestDox("« Duel suivant » ne libère pas le verdict d'un autre duel")]
    public function testNextDuelDoesNotReleaseTheVerdictOfAnotherDuel(): void
    {
        $stale = $this->firstDuel();
        $this->settles($stale);

        // Le greffier garde sa fiche ouverte pendant qu'un second desk règle
        // le duel d'à côté : son appui ne doit pas voler le mur.
        $fresh = $this->duels()[1];
        $this->settles($fresh);

        $this->pressesNext($stale);

        self::assertTrue($this->event()->isFocusedOnDuel($fresh->getId()));
    }

    #[TestDox('« Duel suivant » ne reprend pas le mur à la vue que le commissaire a posée')]
    public function testNextDuelDoesNotTakeTheWallBackFromTheCommissionerChoice(): void
    {
        $duel = $this->firstDuel();
        $this->settles($duel);

        self::getContainer()->get(ProjectScreen::class)($this->event(), MasterView::Ranking);
        $this->pressesNext($duel);

        self::assertSame(MasterView::Ranking, $this->event()->getMasterView());
    }

    #[TestDox('« Duel suivant » sans jeton est refusé')]
    public function testNextDuelWithoutATokenIsRefused(): void
    {
        $duel = $this->firstDuel();
        $this->settles($duel);

        $this->client->request('POST', $this->sheet($duel).'/next', ['_csrf_token' => 'faux']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'a expiré');
        self::assertTrue($this->event()->isFocusedOnDuel($duel->getId()));
    }

    #[TestDox("Une confirmation qui n'a plus lieu d'être ramène à la saisie")]
    public function testAConfirmationThatNoLongerAppliesLeadsBackToTheSheet(): void
    {
        $duel = $this->firstDuel();
        $alice = $duel->getParticipantA();

        // Personne n'a encore la moindre manche : rien n'est décisif.
        $this->client->request('GET', $this->sheet($duel).'/confirm/'.$alice->getId()->toRfc4122());

        self::assertResponseRedirects($this->sheet($duel));
    }

    #[TestDox("Un duel d'une autre partie ramène à la liste")]
    public function testADuelFromAnotherGameLeadsBackToTheList(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/desk/scoring/'.\Symfony\Component\Uid\Uuid::v7()->toRfc4122());

        self::assertResponseRedirects('/e/'.$this->code.'/desk/scoring');
    }

    /**
     * Une manche saisie de bout en bout. La décisive n'est pas un bouton mais
     * un lien vers l'écran de confirmation : c'est là que se prend le risque.
     */
    private function taps(Duel $duel, string $nickname, bool $deciding = false): void
    {
        $this->client->request('GET', $this->sheet($duel));

        if ($deciding) {
            $this->client->clickLink('Manche pour '.$nickname);
            $this->client->submitForm('Confirmer le résultat');

            return;
        }

        $this->client->submitForm('Manche pour '.$nickname);
    }

    /**
     * Un duel joker, sur un tour de plus : le décor compte quatre joueurs, donc
     * un effectif pair et aucune place vide. Émile entre, et le tour suivant
     * porte son duel joker (#135).
     */
    private function aJokerDuel(): Duel
    {
        $this->client->getCookieJar()->clear();
        $this->joins('Émile');

        // Qui entre après le coup d'envoi entre spectateur : on le promeut, et
        // l'effectif passe à cinq — donc une place vide, donc un duel joker.
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $emile = self::getContainer()->get(ParticipantRepository::class)
            ->findOneBy(['nickname' => 'Émile']);
        self::assertInstanceOf(Participant::class, $emile);
        $emile->setRole(ParticipantRole::Player);
        $entityManager->flush();

        $this->takesTheDesk();

        $this->client->request('GET', '/e/'.$this->code.'/desk');
        $this->client->submitForm('Générer le tour 2');
        $this->client->followRedirect();
        $this->client->submitForm('Publier le tour 2');
        $this->client->followRedirect();

        foreach ($this->duels() as $duel) {
            if ($duel->isJoker()) {
                return $duel;
            }
        }

        self::fail('Le tour 2 n\'a pas de duel joker.');
    }

    /** Le duel joué jusqu'au verdict, gagné par son premier camp. */
    private function settles(Duel $duel): void
    {
        $alice = $duel->getParticipantA()->getNickname();

        $this->taps($duel, $alice);
        $this->taps($duel, $alice);
        $this->taps($duel, $alice, true);
    }

    /** L'appui sur « Duel suivant », depuis la fiche du duel. */
    private function pressesNext(Duel $duel): void
    {
        $this->client->request('GET', $this->sheet($duel));
        $this->client->request('POST', $this->sheet($duel).'/next', ['_csrf_token' => $this->token()]);
    }

    private function event(): Event
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        $event = self::getContainer()->get(EventRepository::class)->findOneBy(['joinCode' => $this->code]);
        self::assertInstanceOf(Event::class, $event);

        return $event;
    }

    private function sheet(Duel $duel): string
    {
        return '/e/'.$this->code.'/desk/scoring/'.$duel->getId()->toRfc4122();
    }

    /** Le jeton CSRF de la page affichée : le desk n'en a qu'un, « desk ». */
    private function token(): string
    {
        $field = $this->client->getCrawler()->filter('input[name="_csrf_token"]');

        return 0 === $field->count() ? '' : (string) $field->first()->attr('value');
    }

    private function firstDuel(): Duel
    {
        return $this->duels()[0];
    }

    /**
     * @return list<Duel>
     */
    private function duels(): array
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        return self::getContainer()->get(DuelRepository::class)->findBy([], ['position' => 'ASC']);
    }

    private function reload(Duel $duel): Duel
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        $fresh = self::getContainer()->get(DuelRepository::class)->find($duel->getId());
        self::assertInstanceOf(Duel::class, $fresh);

        return $fresh;
    }

    private function publishes(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/desk');
        $this->client->submitForm('Générer le tour 1');
        $this->client->followRedirect();
        $this->client->submitForm('Publier le tour 1');
        $this->client->followRedirect();
    }

    private function takesTheDesk(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/staff');
        $this->client->submitForm('Entrer comme commissaire', ['password' => self::PASSWORD]);
        $this->client->followRedirect();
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
    }
}
