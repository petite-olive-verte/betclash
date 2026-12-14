<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Core\Domain\MasterView;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Domain\PhaseStatus;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Teams\Domain\Exception\InvalidTeam;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Repository\TeamRepository;
use App\Module\Teams\Service\WriteSlogan;
use App\Tests\Support\Avatars;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;

/**
 * La phase Slogans (#279) : tout membre écrit ou remplace le slogan de son
 * équipe depuis son téléphone, le mur coche sans montrer le texte, et le desk
 * corrige.
 *
 * Le programme est celui de l'Olympiade de Noël : Slogans à la place des
 * duels, puis les matchs d'équipe.
 */
final class SloganTest extends WebTestCase
{
    private const string PASSWORD = 'change-moi';

    private const string MASTER_TOKEN = 'jeton-de-l-ecran-maitre';

    private KernelBrowser $client;

    private string $code;

    /** @var array<string, array<Cookie>> le téléphone de chaque joueur */
    private array $phones = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->code = self::getContainer()->get(OlympiadeFixtures::class)->load()->getJoinCode()->value;
        $this->programmeStartsWithSlogans();

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();

        foreach (['Alice', 'Malo', 'Zoé', 'Lina', 'Curieuse'] as $nickname) {
            $this->joins($nickname);
        }

        $this->joins('Olive');

        self::getContainer()->get(ChangePhase::class)->start($this->event());
        $this->deskComposes(['Les Rennes' => ['Alice', 'Malo'], 'Les Lutins' => ['Zoé', 'Lina']]);
    }

    #[TestDox('Un membre écrit le slogan ; un autre membre de l\'équipe le voit et le remplace')]
    public function testAMemberWritesAndAnotherReplaces(): void
    {
        $this->writes('Alice', '  On   gagne  ensemble  ');

        self::assertResponseRedirects('/e/'.$this->code.'/slogan');
        self::assertSame('On gagne ensemble', $this->team('Les Rennes')->getSlogan());

        $this->as('Malo');
        $this->client->request('GET', '/e/'.$this->code.'/slogan');
        self::assertSelectorTextContains('#team-slogan', '« On gagne ensemble »');

        $this->writes('Malo', 'Plus fort que les ballons');

        self::assertSame('Plus fort que les ballons', $this->team('Les Rennes')->getSlogan());
        self::assertNull($this->team('Les Lutins')->getSlogan());
    }

    #[TestDox('Un joueur sans équipe ne peut pas écrire de slogan : refus lisible')]
    public function testAPlayerWithoutATeamCannotWrite(): void
    {
        $this->as('Curieuse');
        $this->client->request('GET', '/e/'.$this->code.'/slogan');

        self::assertSelectorTextContains('.card__title', 'Tu n\'es dans aucune équipe.');
        self::assertCount(0, $this->client->getCrawler()->filter('form[method="post"]'));

        try {
            self::getContainer()->get(WriteSlogan::class)->byMember($this->event(), $this->participant('Curieuse'), 'Je veux jouer');
            self::fail('Un joueur sans équipe a écrit un slogan.');
        } catch (InvalidTeam $refusal) {
            self::assertStringContainsString('Tu n\'es dans aucune équipe', $refusal->getMessage());
        }

        self::assertSame([null, null], [$this->team('Les Rennes')->getSlogan(), $this->team('Les Lutins')->getSlogan()]);
    }

    #[TestDox('Le slogan ne s\'écrit qu\'à son équipe : celui de Zoé ne touche pas l\'équipe d\'Alice')]
    public function testAPlayerOnlyWritesForHerOwnTeam(): void
    {
        $this->writes('Zoé', 'Le vert gagne');

        self::assertSame('Le vert gagne', $this->team('Les Lutins')->getSlogan());
        self::assertNull($this->team('Les Rennes')->getSlogan());
    }

    #[TestDox('Un slogan vide ou trop long est refusé, la saisie gardée')]
    public function testAnEmptyOrTooLongSloganIsRefused(): void
    {
        $this->writes('Alice', '   ');
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'Écris un slogan.');

        $this->writes('Alice', \str_repeat('a', Team::SLOGAN_MAX_LENGTH + 1));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'Un slogan tient en 140 caractères au plus.');
        self::assertNull($this->team('Les Rennes')->getSlogan());
    }

    #[TestDox('Le mur montre les slogans à l\'ouverture de la phase, et coche l\'équipe qui a déposé sans montrer le texte')]
    public function testTheWallTicksWithoutTheText(): void
    {
        self::assertSame(MasterView::Slogans, $this->event()->getMasterView());

        $this->writes('Alice', 'Secret jusqu\'au vote');

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/e/'.$this->code.'/master?t='.self::MASTER_TOKEN);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.master-grid__meta', '1 sur 2 déposé');
        self::assertCount(1, $this->client->getCrawler()->filter('.master-slogan--written'));
        self::assertStringNotContainsString('Secret jusqu', (string) $this->client->getResponse()->getContent());
    }

    #[TestDox('Le desk lit les slogans et en corrige un')]
    public function testTheDeskCorrectsASlogan(): void
    {
        $this->writes('Zoé', 'Le vret gagne');

        $this->takesTheDesk();
        $crawler = $this->client->request('GET', '/e/'.$this->code.'/desk/slogans');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#slogan-'.$this->team('Les Lutins')->getId()->toRfc4122(), '« Le vret gagne »');

        $form = $crawler->filter('#slogan-'.$this->team('Les Lutins')->getId()->toRfc4122().' form')->form();
        $form['slogan'] = 'Le vert gagne';
        $this->client->submit($form);

        self::assertResponseRedirects('/e/'.$this->code.'/desk/slogans');
        self::assertSame('Le vert gagne', $this->team('Les Lutins')->getSlogan());
    }

    #[TestDox('Former les équipes pendant les slogans ne ramène pas le mur au draft')]
    public function testFormingTeamsKeepsTheWallOnSlogans(): void
    {
        self::assertSame(MasterView::Slogans, $this->event()->getMasterView());
        self::assertCount(2, self::getContainer()->get(TeamRepository::class)->findAll());
    }

    #[TestDox('Une correction vide du desk est refusée, la saisie gardée sous son équipe')]
    public function testTheDeskCorrectionIsCheckedToo(): void
    {
        $this->takesTheDesk();
        $team = $this->team('Les Lutins')->getId()->toRfc4122();
        $crawler = $this->client->request('GET', '/e/'.$this->code.'/desk/slogans');
        $form = $crawler->filter('#slogan-'.$team.' form')->form();
        $form['slogan'] = \str_repeat('a', Team::SLOGAN_MAX_LENGTH + 1);
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#slogan-'.$team.' .field__error', 'Un slogan tient en 140 caractères au plus.');
        self::assertSame(\str_repeat('a', Team::SLOGAN_MAX_LENGTH + 1), $this->client->getCrawler()->filter('#slogan-input-'.$team)->text());
        self::assertNull($this->team('Les Lutins')->getSlogan());
    }

    #[TestDox('Au desk, la phase Slogans est un jour d\'équipes : Les équipes, Les slogans, Les matchs, sans les duels ; le guide mène aux deux gestes')]
    public function testTheDeskIsOnTheTeamsDay(): void
    {
        $this->takesTheDesk();
        $crawler = $this->client->request('GET', '/e/'.$this->code.'/desk/direction');

        $links = $crawler->filter('.desk-bar a')->each(static fn ($link): string => (string) $link->attr('href'));
        self::assertContains('/e/'.$this->code.'/desk/slogans', $links);
        self::assertContains('/e/'.$this->code.'/desk/teams', $links);
        self::assertNotContains('/e/'.$this->code.'/desk/scoring', $links);
        self::assertStringContainsString('Faire écrire les slogans', $crawler->filter('body')->text());
        self::assertStringContainsString('0 / 2 déposés', $crawler->filter('body')->text());
    }

    #[TestDox('Sur les autres pages du téléphone, un bandeau mène au slogan pendant sa phase')]
    public function testABannerLeadsToTheSlogan(): void
    {
        $this->as('Alice');
        $crawler = $this->client->request('GET', '/e/'.$this->code.'/rankings');

        self::assertCount(1, $crawler->filter('a.vote-call[href="/e/'.$this->code.'/slogan"]'));
    }

    #[TestDox('Partie lancée, phase Slogans pas encore ouverte : le slogan est refusé, au téléphone comme au desk')]
    public function testASloganBeforeItsPhaseIsRefused(): void
    {
        $this->as('Alice');
        $phone = $this->client->request('GET', '/e/'.$this->code.'/slogan')->filter('form[method="post"]')->form();
        $this->takesTheDesk();
        $team = $this->team('Les Rennes')->getId()->toRfc4122();
        $desk = $this->client->request('GET', '/e/'.$this->code.'/desk/slogans')->filter('#slogan-'.$team.' form')->form();
        $this->sloganPhaseGoesBackToPending();

        $this->client->submit($desk, ['slogan' => 'Trop tôt']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'la phase Slogans n\'est pas ouverte');

        $this->as('Alice');
        $this->client->submit($phone, ['slogan' => 'Trop tôt']);
        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->team('Les Rennes')->getSlogan());
    }

    #[TestDox('Pendant la phase Slogans, l\'onglet Slogan remplace Jeux sur le téléphone')]
    public function testTheSloganTabTakesThePlaceOfGames(): void
    {
        $this->as('Alice');
        $this->client->request('GET', '/e/'.$this->code.'/slogan');

        self::assertSelectorTextContains('.nav__tab--current', 'Slogan');
        self::assertCount(0, $this->client->getCrawler()->filter('.nav a[href$="/games"]'));
    }

    #[TestDox('Avant l\'ouverture de la phase, la page dit que les slogans ne s\'écrivent pas encore')]
    public function testThePageSaysTheSlogansAreNotOpenYet(): void
    {
        $this->sloganPhaseGoesBackToPending();

        $this->as('Alice');
        $this->client->request('GET', '/e/'.$this->code.'/slogan');

        self::assertSelectorTextContains('.card__title', 'Les slogans ne s\'écrivent pas encore.');
        self::assertCount(0, $this->client->getCrawler()->filter('form[method="post"]'));
    }

    /**
     * La partie tourne, mais sa phase Slogans attend : un programme où elle
     * vient plus tard.
     */
    private function sloganPhaseGoesBackToPending(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        foreach ($this->event()->getPhases() as $phase) {
            if (PhaseKind::Slogans === $phase->getKind()) {
                (new \ReflectionProperty(Phase::class, 'status'))->setValue($phase, PhaseStatus::Pending);
            }
        }

        $entityManager->flush();
    }

    /** Le programme de Noël : Slogans en premier, à la place des duels. */
    private function programmeStartsWithSlogans(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $event = $this->event();

        foreach ($event->getPhases() as $phase) {
            if (PhaseKind::Duels === $phase->getKind()) {
                $event->getPhases()->removeElement($phase);
                $entityManager->remove($phase);
            }
        }

        $entityManager->flush();
        $slogans = new Phase($event, 1, PhaseKind::Slogans, 'Slogans');
        $event->addPhase($slogans);
        $entityManager->persist($slogans);
        $entityManager->flush();
    }

    private function writes(string $nickname, string $slogan): void
    {
        $this->as($nickname);
        $crawler = $this->client->request('GET', '/e/'.$this->code.'/slogan');
        $form = $crawler->filter('form[method="post"]');

        if (0 === $form->count()) {
            return;
        }

        $this->client->submit($form->form(), ['slogan' => $slogan]);
    }

    /**
     * Le desk compose les équipes comme le soir de Noël : la partie lancée,
     * des équipes nommées sans capitaine, puis les joueurs placés (#283).
     *
     * @param array<string, list<string>> $rosters
     */
    private function deskComposes(array $rosters): void
    {
        $this->takesTheDesk();

        foreach (\array_keys($rosters) as $name) {
            $crawler = $this->client->request('GET', '/e/'.$this->code.'/desk/teams');
            $this->client->submit($crawler->filter('form[action$="/desk/teams/name"]')->form(), ['name' => $name]);
        }

        foreach ($rosters as $name => $nicknames) {
            foreach ($nicknames as $nickname) {
                // Deux touches (#295) : la puce du joueur, puis la carte de
                // son équipe.
                $crawler = $this->client->request('GET', '/e/'.$this->code.'/desk/teams');
                $chip = $crawler->filter('a.compose-chip')->reduce(static fn (Crawler $chip): bool => $nickname === \trim($chip->filter('.compose-chip__name')->text()));
                $crawler = $this->client->click($chip->link());
                $this->client->submit($crawler->selectButton(\sprintf('Placer %s ici — %s', $nickname, $name))->form());
            }
        }
    }

    private function team(string $name): Team
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $team = self::getContainer()->get(TeamRepository::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Team::class, $team);

        return $team;
    }

    private function event(): Event
    {
        $event = self::getContainer()->get(EventRepository::class)->findOneBy([]);
        self::assertInstanceOf(Event::class, $event);

        return $event;
    }

    private function participant(string $nickname): Participant
    {
        $participant = self::getContainer()->get(ParticipantRepository::class)->findOneBy(['nickname' => $nickname]);
        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }

    private function takesTheDesk(): void
    {
        $this->as('Olive');
        $this->client->request('GET', '/e/'.$this->code.'/staff');
        $this->client->submitForm('Entrer comme commissaire', ['password' => self::PASSWORD]);
        $this->client->followRedirect();
    }

    private function as(string $nickname): void
    {
        $this->client->getCookieJar()->clear();

        foreach ($this->phones[$nickname] as $cookie) {
            $this->client->getCookieJar()->set($cookie);
        }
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
        $this->phones[$nickname] = $this->client->getCookieJar()->all();
    }
}
