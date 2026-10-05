<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\ParticipantStatus;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Duels\Domain\DuelStatus;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Repository\DuelRepository;
use App\Module\Duels\Service\GenerateRound;
use App\Module\Duels\Service\PublishRound;
use App\Tests\Support\Avatars;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Les gestes du desk qui engagent (#147).
 *
 * Un pouce qui glisse ne lance pas la partie, ne ferme pas une phase et ne
 * déclare pas un forfait. Chacun de ces gestes passe par un écran qui dit ce
 * qu'il engage, comme la manche décisive le fait depuis MVP-14.
 *
 * Ce qu'on regarde à chaque fois est la même chose en deux temps : le premier
 * appui n'écrit **rien** et rend l'écran, le second agit.
 */
final class DeskEngagementTest extends WebTestCase
{
    private const string PASSWORD = 'change-moi';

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

        foreach (['Alice', 'Bob', 'Chloé'] as $nickname) {
            $this->joins($nickname);
            $this->client->getCookieJar()->clear();
        }

        $this->joins('Olive');
        $this->takesTheDesk();
    }

    #[TestDox('Lancer la partie mène à un écran qui dit ce que le lancement engage, sans rien lancer')]
    public function testStartingTheEventLeadsToAScreenThatSaysWhatItEngages(): void
    {
        $this->client->request('GET', $this->direction());
        $this->client->clickLink('Lancer la partie');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.header__title', 'Lancer la partie');
        self::assertSelectorTextContains('.engage', 'catalogue');
        self::assertSame(EventStatus::Open, $this->event()->getStatus(), 'le premier appui n\'écrit rien');
    }

    #[TestDox('Le second appui lance la partie')]
    public function testTheSecondPressStartsTheEvent(): void
    {
        $this->starts();

        self::assertResponseRedirects($this->direction());
        self::assertSame(EventStatus::Running, $this->event()->getStatus());
    }

    #[TestDox('Un écran de lancement validé après le lancement ne ferme pas la première phase')]
    public function testALaunchScreenConfirmedAfterTheLaunchDoesNotCloseTheFirstPhase(): void
    {
        $this->client->request('GET', $this->direction());
        $this->client->clickLink('Lancer la partie');

        // La partie démarre ailleurs — un second desk, ou le même après un
        // retour d'historique — pendant que l'écran de validation attend.
        $token = $this->tokenOfTheOpenForm();
        $this->startsElsewhere();

        $this->client->request('POST', $this->direction().'/phase', [
            '_csrf_token' => $token,
            'engage' => 'start',
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'a changé');
        self::assertNotNull($this->event()->getActivePhase(), 'la première phase doit rester ouverte');
    }

    #[TestDox('Passer à la phase suivante compte les rencontres perdues sur l\'écran de validation')]
    public function testMovingToTheNextPhaseCountsTheLostFixturesOnTheScreen(): void
    {
        $this->starts();
        $duel = $this->playedDuelOf($this->publishARound());

        $this->client->request('GET', $this->direction());
        $this->client->clickLink('Passer à la phase suivante');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.engage', '2 rencontres non jouées');
        self::assertSame(DuelStatus::Announced, $this->reload($duel)->getStatus());

        $this->client->submitForm('Confirmer le passage');

        self::assertResponseRedirects($this->direction());
        self::assertSame(DuelStatus::Cancelled, $this->reload($duel)->getStatus());
    }

    #[TestDox('Le forfait nomme le joueur sur l\'écran de validation, et ne le sort qu\'au second appui')]
    public function testTheForfeitNamesThePlayerAndOnlyTakesThemOutOnTheSecondPress(): void
    {
        $this->client->request('GET', $this->direction());
        $this->client->clickLink('Forfait de Alice');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.header__title', 'Forfait de Alice');
        self::assertSame(ParticipantStatus::Active, $this->participant('Alice')->getStatus());

        $this->client->submitForm('Confirmer le forfait');

        self::assertResponseRedirects($this->direction());
        self::assertSame(ParticipantStatus::Withdrawn, $this->participant('Alice')->getStatus());
    }

    #[TestDox('Le nouveau lien dit qu\'il révoquera les sessions du joueur avant de le produire')]
    public function testTheNewLinkSaysItWillRevokeTheSessionsBeforeProducingIt(): void
    {
        $this->client->request('GET', $this->direction());
        $this->client->clickLink('Nouveau lien pour Alice');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.engage', 'sessions');
        self::assertSelectorNotExists('.recovery__qr');

        $this->client->submitForm('Confirmer le nouveau lien');

        self::assertResponseRedirects($this->direction());

        // Le QR est là une fois, et une seule : la page le lit et l'efface.
        $this->client->followRedirect();
        self::assertSelectorExists('.recovery__qr');

        $this->client->request('GET', $this->direction());
        self::assertSelectorNotExists('.recovery__qr');
    }

    #[TestDox('Annuler un duel relit le motif sur l\'écran de validation, sans le redemander')]
    public function testCancellingADuelReadsTheReasonBackWithoutAskingAgain(): void
    {
        $this->starts();
        $duel = $this->playedDuelOf($this->publishARound());

        $this->client->request('GET', $this->disputes());
        $this->client->submitForm('Annuler ce duel', [
            'reason' => 'Match arrangé — pacte de partage constaté.',
            'replay' => '1',
        ], 'GET');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.engage', 'Match arrangé — pacte de partage constaté.');
        self::assertSelectorNotExists('input[name="reason"][type="text"]');
        self::assertSame(DuelStatus::Announced, $this->reload($duel)->getStatus());

        $this->client->submitForm('Confirmer l\'annulation');

        self::assertResponseRedirects($this->disputes());

        $stopped = $this->reload($duel);
        self::assertSame(DuelStatus::Cancelled, $stopped->getStatus());
        self::assertSame('Match arrangé — pacte de partage constaté.', $stopped->getCancelReason());
        self::assertTrue($stopped->isReplayed());
    }

    #[TestDox('Un motif vide est refusé avant l\'écran de validation')]
    public function testAnEmptyReasonIsRefusedBeforeTheConfirmationScreen(): void
    {
        $this->starts();
        $duel = $this->playedDuelOf($this->publishARound());

        $this->client->request('GET', $this->disputes());
        $this->client->submitForm('Annuler ce duel', ['reason' => '   '], 'GET');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'motif');
        self::assertSame(DuelStatus::Announced, $this->reload($duel)->getStatus());
    }

    #[TestDox('La relance fait retaper le code de partie')]
    public function testTheRestartMakesYouRetypeTheJoinCode(): void
    {
        $this->starts();

        $this->client->request('GET', $this->direction());
        $this->client->clickLink('Relancer la partie');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.header__title', 'Relancer la partie');
        self::assertSelectorExists('input[name="code"]');
        self::assertSame(EventStatus::Running, $this->event()->getStatus());
    }

    #[TestDox('Un code retapé faux ne relance rien, et le dit')]
    public function testAWrongRetypedCodeRestartsNothing(): void
    {
        $this->starts();
        $identifier = $this->event()->getId()->toRfc4122();

        $this->client->request('GET', $this->direction());
        $this->client->clickLink('Relancer la partie');
        $this->client->submitForm('Confirmer la relance', ['code' => 'ZZZZZZ']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'code de partie');
        self::assertSame($identifier, $this->event()->getId()->toRfc4122());
        self::assertSame(EventStatus::Running, $this->event()->getStatus());
    }

    #[TestDox('Un code retapé illisible est refusé comme un autre, pas en incident')]
    public function testAnUnreadableRetypedCodeIsRefusedLikeAnyOther(): void
    {
        $this->starts();

        // Ni la bonne longueur, ni l'alphabet : c'est la faute de frappe la plus
        // probable à une main, et elle doit arrêter le commissaire — pas lui
        // rendre une page d'erreur.
        foreach (['ABC', 'O0IL1S', 'chaîne bien trop longue'] as $typo) {
            $this->client->request('GET', $this->direction());
            $this->client->clickLink('Relancer la partie');
            $this->client->submitForm('Confirmer la relance', ['code' => $typo]);

            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'code saisi : '.$typo);
            self::assertSelectorTextContains('.field__error', 'code de partie');
            self::assertSame(EventStatus::Running, $this->event()->getStatus());
        }
    }

    #[TestDox('Le bon code relance la partie, sous le même code et avec les mêmes joueurs')]
    public function testTheRightCodeRestartsTheEventUnderTheSameCode(): void
    {
        $this->starts();
        $previous = $this->event()->getId()->toRfc4122();

        $this->client->request('GET', $this->direction());
        $this->client->clickLink('Relancer la partie');
        $this->client->submitForm('Confirmer la relance', ['code' => \strtolower($this->code)]);

        self::assertResponseRedirects($this->direction());

        $restart = $this->event();
        self::assertNotSame($previous, $restart->getId()->toRfc4122());
        self::assertSame(EventStatus::Open, $restart->getStatus());
        self::assertCount(4, $restart->getParticipants());
    }

    #[TestDox('Le commissaire garde son desk après la relance')]
    public function testTheCommissionerKeepsTheDeskAfterTheRestart(): void
    {
        $this->starts();
        $this->restarts();

        $this->client->request('GET', $this->direction());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.header__title', 'Direction');
    }

    #[TestDox('La Direction dit sous quel code la partie précédente a été archivée')]
    public function testTheDirectionSaysUnderWhichCodeThePreviousEventWasArchived(): void
    {
        $this->starts();
        $this->restarts();

        $archived = $this->event()->getRestartedFrom();
        self::assertInstanceOf(Event::class, $archived);

        $this->client->request('GET', $this->direction());

        self::assertSelectorTextContains('.lineage', $archived->getJoinCode()->value);
    }

    #[TestDox('Un second appui sur une relance déjà faite ne monte pas une troisième partie')]
    public function testASecondPressOnAnAlreadyDoneRestartDoesNotBuildAThirdEvent(): void
    {
        $this->starts();

        $this->client->request('GET', $this->direction());
        $this->client->clickLink('Relancer la partie');

        $token = $this->tokenOfTheOpenForm();
        $stale = $this->event()->getId()->toRfc4122();

        $this->restarts();
        $current = $this->event()->getId()->toRfc4122();

        $this->client->request('POST', $this->direction().'/restart', [
            '_csrf_token' => $token,
            'engage' => $stale,
            'code' => $this->code,
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame($current, $this->event()->getId()->toRfc4122());
    }

    #[TestDox('Un formulaire de validation sans jeton valide n\'agit pas, et le dit')]
    public function testAConfirmationFormWithoutAValidTokenDoesNotActAndSaysSo(): void
    {
        $this->client->request('POST', $this->direction().'/phase', [
            '_csrf_token' => 'au-hasard',
            'engage' => 'start',
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'a expiré');
        self::assertSame(EventStatus::Open, $this->event()->getStatus());
    }

    #[TestDox('On renonce depuis n\'importe quel écran de validation, sans que rien ne s\'écrive')]
    public function testOneGivesUpFromAnyConfirmationScreenWithoutWritingAnything(): void
    {
        $this->starts();
        $duel = $this->playedDuelOf($this->publishARound());
        $identifier = $this->event()->getId()->toRfc4122();

        foreach ($this->everyConfirmationScreen() as $gesture => $open) {
            $open();

            self::assertResponseIsSuccessful($gesture);

            // Deux chemins de sortie sur l'écran, et aucun n'écrit : celui du
            // haut pour le pouce qui remonte, celui du bas sous le bouton.
            $this->client->clickLink('Renoncer');
            self::assertResponseIsSuccessful($gesture);

            $open();
            $this->client->clickLink('Revenir');
            self::assertResponseIsSuccessful($gesture);
        }

        // Rien n'a bougé : ni le programme, ni la salle, ni le duel, ni la partie.
        self::assertSame($identifier, $this->event()->getId()->toRfc4122());
        self::assertSame(EventStatus::Running, $this->event()->getStatus());
        self::assertSame('Samedi — duels', $this->event()->getActivePhase()?->getLabel());
        self::assertSame(ParticipantStatus::Active, $this->participant('Alice')->getStatus());
        self::assertSame(DuelStatus::Announced, $this->reload($duel)->getStatus());
    }

    /**
     * Les six écrans de validation, chacun derrière le geste qui l'ouvre.
     *
     * @return iterable<string, callable(): void>
     */
    private function everyConfirmationScreen(): iterable
    {
        // « Lancer la partie » n'est pas dans la liste : la partie est lancée
        // ici, et son écran ne s'ouvre plus. Il a son propre cas de test.
        yield 'phase suivante' => function (): void {
            $this->client->request('GET', $this->direction());
            $this->client->clickLink('Passer à la phase suivante');
        };
        yield 'relance' => function (): void {
            $this->client->request('GET', $this->direction());
            $this->client->clickLink('Relancer la partie');
        };
        yield 'forfait' => function (): void {
            $this->client->request('GET', $this->direction());
            $this->client->clickLink('Forfait de Alice');
        };
        yield 'nouveau lien' => function (): void {
            $this->client->request('GET', $this->direction());
            $this->client->clickLink('Nouveau lien pour Alice');
        };
        yield 'annuler ce duel' => function (): void {
            $this->client->request('GET', $this->disputes());
            $this->client->submitForm('Annuler ce duel', ['reason' => 'On verra plus tard.'], 'GET');
        };
    }

    #[TestDox('L\'aperçu du tour dit ce que la publication engage')]
    public function testTheRoundPreviewSaysWhatPublishingEngages(): void
    {
        $this->starts();

        $this->client->request('GET', $this->rounds());
        $this->client->submitForm('Générer le tour');
        $this->client->followRedirect();

        self::assertSelectorTextContains('.engage', 'marché');
    }

    private function starts(): void
    {
        $this->client->request('GET', $this->direction());
        $this->client->clickLink('Lancer la partie');
        $this->client->submitForm('Confirmer le lancement');
    }

    /** La partie démarre hors de l'écran que le client tient ouvert. */
    private function startsElsewhere(): void
    {
        $event = $this->event();
        self::getContainer()->get(\App\Module\Core\Service\ChangePhase::class)->start($event);
    }

    private function restarts(): void
    {
        $this->client->request('GET', $this->direction());
        $this->client->clickLink('Relancer la partie');
        $this->client->submitForm('Confirmer la relance', ['code' => $this->code]);
    }

    private function tokenOfTheOpenForm(): string
    {
        $token = $this->client->getCrawler()->filter('input[name="_csrf_token"]')->first()->attr('value');
        self::assertNotNull($token);

        return $token;
    }

    private function direction(): string
    {
        return '/e/'.$this->code.'/desk/direction';
    }

    private function disputes(): string
    {
        return '/e/'.$this->code.'/desk/disputes';
    }

    private function rounds(): string
    {
        return '/e/'.$this->code.'/desk';
    }

    private function event(): Event
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        $event = self::getContainer()->get(EventRepository::class)->findOneBy(['joinCode' => $this->code]);
        self::assertInstanceOf(Event::class, $event);

        return $event;
    }

    private function participant(string $nickname): Participant
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $participant = self::getContainer()->get(ParticipantRepository::class)
            ->findOneBy(['event' => $this->event(), 'nickname' => $nickname]);
        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }

    private function reload(Duel $duel): Duel
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $relu = self::getContainer()->get(DuelRepository::class)->find($duel->getId());
        self::assertInstanceOf(Duel::class, $relu);

        return $relu;
    }

    private function playedDuelOf(Round $round): Duel
    {
        foreach ($round->getDuels() as $duel) {
            if (!$duel->isJoker()) {
                return $duel;
            }
        }

        self::fail('Le tour n\'a pas de duel joué.');
    }

    private function publishARound(): Round
    {
        $event = $this->event();

        return self::getContainer()->get(PublishRound::class)(
            $event,
            self::getContainer()->get(GenerateRound::class)($event),
        );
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
