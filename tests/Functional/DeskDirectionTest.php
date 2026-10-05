<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\ParticipantStatus;
use App\Module\Core\Domain\PhaseStatus;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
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
 * Les deux onglets du commissaire (MVP-19, artboards « Desk · Direction » et
 * « Desk · Litiges »).
 *
 * On regarde ce que le commissaire obtient en appuyant, et ce qu'on lui
 * refuse : c'est un écran tenu debout, à une main, au milieu du bruit.
 */
final class DeskDirectionTest extends WebTestCase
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

    #[TestDox('Avant le lancement, le guide coche le catalogue, le lobby et les joueurs, et la barre rappelle de lancer la partie')]
    public function testBeforeTheLaunchTheGuideTicksWhatIsReadyAndTheBarAsksToLaunch(): void
    {
        $crawler = $this->client->request('GET', $this->direction());

        self::assertSelectorTextContains('#guide .guide__moment', 'Avant le lancement');
        // Quatorze jeux au catalogue, le mur sur le lobby, quatre joueurs : prêt.
        self::assertStringContainsString('Faire le catalogue', $crawler->filter('#guide .guide__step--done')->eq(0)->text());
        self::assertSelectorTextContains('#guide .guide__step--next', 'Lancer la partie');

        // Où qu'on soit dans le desk, la barre dit ce qui vient.
        $this->client->request('GET', '/e/'.$this->code.'/desk/games');
        self::assertSelectorTextContains('.desk-next__label', 'Lancer la partie');
    }

    #[TestDox('Un tour publié, le guide passe à la saisie et compte les duels réglés')]
    public function testOnceARoundIsPublishedTheGuideMovesOnToScoring(): void
    {
        $this->starts();
        $round = $this->publishARound();

        $this->client->request('GET', $this->direction());

        self::assertSelectorTextContains('#guide .guide__moment', 'Samedi — duels');
        self::assertSelectorTextContains('#guide .guide__step--next', 'Saisir les manches');
        self::assertSelectorTextContains('#guide .guide__step--next', \sprintf('Tour 1 : 0 / %d duels réglés.', \count($round->getDuels())));
        self::assertSelectorTextContains('.desk-next__label', 'Saisir les manches');
    }

    #[TestDox("Un joueur sans le mot de passe n'atteint pas la Direction")]
    public function testAPlayerWithoutThePasswordDoesNotReachTheDirection(): void
    {
        $this->client->getCookieJar()->clear();
        $this->joins('Curieuse');

        $this->client->request('GET', $this->direction());

        self::assertResponseRedirects('/e/'.$this->code.'/staff');
    }

    #[TestDox('La Direction dit que la partie n\'est pas lancée, et propose de la lancer')]
    public function testTheDirectionSaysTheEventIsNotStartedAndOffersToStartIt(): void
    {
        $this->client->request('GET', $this->direction());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.phase-card__title', 'n\'est pas lancée');
        self::assertSelectorExists('a:contains("Lancer la partie")');
    }

    #[TestDox('Lancer la partie ouvre la phase des duels')]
    public function testStartingTheEventOpensTheDuelsPhase(): void
    {
        $this->starts();

        self::assertResponseRedirects($this->direction());
        self::assertSame(EventStatus::Running, $this->event()->getStatus());
        self::assertSame(PhaseStatus::Active, $this->phaseAt(0)->getStatus());
    }

    #[TestDox('Avant de changer de phase, l\'écran dit ce qui va tomber')]
    public function testBeforeChangingPhaseTheScreenSaysWhatWillFall(): void
    {
        $this->starts();
        $this->publishARound();

        $this->client->request('GET', $this->direction());

        // Quatre joueurs, donc deux duels : c'est ce qu'on perdrait. L'écran
        // dit « rencontres » depuis MVP-21 : le dimanche, ce que la clôture
        // emporte sont des matchs d'équipe, et le même nombre les additionne.
        self::assertSelectorTextContains('.card__hint', '2 rencontres non jouées seront annulées');

        // Et les marchés qui tomberaient avec eux : le commissaire décide « en
        // connaissance de cause », donc il lit les deux comptes, pas un seul.
        self::assertSelectorTextContains('.card__hint', '2 marchés remboursés');
    }

    #[TestDox('Passer à la phase suivante annule ce qui restait en suspens')]
    public function testMovingToTheNextPhaseCancelsWhatWasStillPending(): void
    {
        $this->starts();
        $duel = $this->playedDuelOf($this->publishARound());

        $this->client->request('GET', $this->direction());
        $this->client->clickLink('Passer à la phase suivante');
        $this->client->submitForm('Confirmer le passage');

        self::assertResponseRedirects($this->direction());
        self::assertSame(DuelStatus::Cancelled, $this->reload($duel)->getStatus());
    }

    #[TestDox('Un formulaire sans jeton valide ne fait pas avancer le programme')]
    public function testAFormWithoutAValidTokenDoesNotAdvanceTheProgramme(): void
    {
        $this->client->request('POST', $this->direction().'/phase', ['_csrf_token' => 'au-hasard']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(EventStatus::Open, $this->event()->getStatus());
    }

    #[TestDox('Le forfait sort le joueur, et la liste le dit')]
    public function testTheForfeitTakesThePlayerOutAndTheListSaysSo(): void
    {
        $this->client->request('GET', $this->direction());
        $this->client->clickLink('Forfait de Alice');
        $this->client->submitForm('Confirmer le forfait');

        self::assertResponseRedirects($this->direction());
        self::assertSame(ParticipantStatus::Withdrawn, $this->participant('Alice')->getStatus());

        $this->client->request('GET', $this->direction());
        self::assertSelectorTextContains('.roster__row', 'forfait');
    }

    #[TestDox('Le commissaire arrête un duel avec son motif')]
    public function testTheCommissionerStopsADuelWithItsReason(): void
    {
        $this->starts();
        $duel = $this->playedDuelOf($this->publishARound());

        $this->client->request('GET', $this->disputes());
        $this->client->submitForm('Annuler ce duel', [
            'reason' => 'Match arrangé — pacte de partage constaté.',
            'replay' => '1',
        ], 'GET');
        $this->client->submitForm('Confirmer l\'annulation');

        self::assertResponseRedirects($this->disputes());

        $stopped = $this->reload($duel);
        self::assertSame(DuelStatus::Cancelled, $stopped->getStatus());
        self::assertSame('Match arrangé — pacte de partage constaté.', $stopped->getCancelReason());
        self::assertTrue($stopped->isReplayed());
    }

    #[TestDox('Le motif et le « à rejouer » restent lisibles après l\'annulation')]
    public function testTheReasonAndTheReplayFlagStayLegibleAfterTheCancellation(): void
    {
        $this->starts();
        $duel = $this->playedDuelOf($this->publishARound());

        $this->client->request('GET', $this->disputes());
        $this->client->submitForm('Annuler ce duel', [
            'reason' => 'Manette cassée au troisième point.',
            'replay' => '1',
        ], 'GET');
        $this->client->submitForm('Confirmer l\'annulation');

        // Une décision « lisible par tous et pas seulement par moi » : elle
        // doit rester à l'écran une fois prise, et non disparaître avec le
        // formulaire qui l'a portée.
        $this->client->request('GET', $this->disputes());

        self::assertSelectorTextContains('.cancelled', 'Manette cassée au troisième point.');
        self::assertSelectorTextContains('.cancelled', 'À rejouer');
    }

    #[TestDox('Un duel annulé sans rejeu le dit aussi')]
    public function testACancelledDuelWithoutAReplaySaysSoToo(): void
    {
        $this->starts();
        $duel = $this->playedDuelOf($this->publishARound());

        $this->client->request('GET', $this->disputes());
        $this->client->submitForm('Annuler ce duel', ['reason' => 'Forfait des deux côtés.'], 'GET');
        $this->client->submitForm('Confirmer l\'annulation');

        $this->client->request('GET', $this->disputes());

        self::assertSelectorTextContains('.cancelled', 'Forfait des deux côtés.');
        self::assertSelectorTextContains('.cancelled', 'Sans rejeu');
    }

    #[TestDox('Un motif vide n\'annule rien, et le dit')]
    public function testAnEmptyReasonCancelsNothingAndSaysSo(): void
    {
        $this->starts();
        $duel = $this->playedDuelOf($this->publishARound());

        $this->client->request('POST', $this->disputes().'/cancel', [
            '_csrf_token' => $this->csrf(),
            'duel' => $duel->getId()->toRfc4122(),
            'reason' => '   ',
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'motif');
        self::assertSame(DuelStatus::Announced, $this->reload($duel)->getStatus());
    }

    #[TestDox('Un duel réglé ne figure pas parmi ceux qu\'on peut arrêter')]
    public function testASettledDuelIsNotAmongThoseThatCanBeStopped(): void
    {
        $this->starts();
        $duel = $this->playedDuelOf($this->publishARound());

        $recordLeg = self::getContainer()->get(\App\Module\Duels\Service\RecordLeg::class);
        $recordLeg($duel, $duel->getParticipantA(), $duel->getParticipantA());
        $recordLeg($duel, $duel->getParticipantA(), $duel->getParticipantA());
        $recordLeg($duel, $duel->getParticipantA(), $duel->getParticipantA());

        $this->client->request('GET', $this->disputes());

        // Il n'a plus de formulaire d'annulation : le desk ne propose pas ce
        // qu'il devra refuser (MVP-26 le fera en console).
        self::assertSelectorNotExists('input[value="'.$duel->getId()->toRfc4122().'"]');
        self::assertSelectorExists('form.dispute__form');
    }

    /**
     * Le jeton du desk, lu sur un écran qui en porte un.
     *
     * Depuis #147 la section Direction n'a plus de formulaire : ses gestes sont
     * des liens vers l'écran qui dit ce qu'ils engagent, et c'est cet écran-là
     * qui porte le seul formulaire qui écrit.
     */
    private function csrf(): string
    {
        $this->client->request('GET', $this->direction().'/engage/next');

        $token = $this->client->getCrawler()->filter('input[name="_csrf_token"]')->first()->attr('value');
        self::assertNotNull($token);

        return $token;
    }

    /**
     * Le lancement passe par son écran de validation depuis #147 : deux appuis,
     * comme le commissaire le fait.
     */
    private function starts(): void
    {
        $this->client->request('GET', $this->direction());
        $this->client->clickLink('Lancer la partie');
        $this->client->submitForm('Confirmer le lancement');
    }

    private function direction(): string
    {
        return '/e/'.$this->code.'/desk/direction';
    }

    private function disputes(): string
    {
        return '/e/'.$this->code.'/desk/disputes';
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

        $participant = self::getContainer()->get(ParticipantRepository::class)->findOneBy(['nickname' => $nickname]);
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

    /** La n-ième phase du programme, sans détour par un accès nullable. */
    private function phaseAt(int $index): Phase
    {
        $phase = $this->event()->getPhases()[$index];
        self::assertInstanceOf(Phase::class, $phase);

        return $phase;
    }
}
