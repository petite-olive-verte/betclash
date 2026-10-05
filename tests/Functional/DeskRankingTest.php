<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Admin\Service\ApplyPenalty;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\OutcomeDraft;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Service\OpenMarket;
use App\Module\Betting\Service\PlaceBet;
use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Duels\Service\GenerateRound;
use App\Module\Duels\Service\PublishRound;
use App\Module\Duels\Service\RecordLeg;
use App\Module\Titles\Contract\CeremonyReaderInterface;
use App\Module\Titles\Service\ComputeTitles;
use App\Tests\Support\Avatars;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;

/**
 * La section Classements du desk (#138) : les classements du téléphone, et le
 * total du Champion absolu tel que la cérémonie le décernerait à l'instant.
 *
 * On regarde ce que le commissaire lit. Le calcul du total a son test sans
 * base (`tests/Unit/Module/Titles/Domain/RankSumTest.php`) ; ce qui se vérifie
 * ici, c'est ce qu'on lui donne à sommer, et que la page dise la même chose
 * que la cérémonie.
 */
final class DeskRankingTest extends WebTestCase
{
    use StartsTheGame;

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
    }

    #[TestDox('Le desk montre cinq classements, dans l\'ordre : duels, équipes, paris, créateurs, total')]
    public function testTheDeskShowsFiveRankingsInOrder(): void
    {
        $this->joins('Olive');
        $this->takesTheDesk();

        $crawler = $this->client->request('GET', $this->url());

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['Duels', 'Équipes', 'Paris', 'Créateurs', 'Total'],
            $crawler->filter('main h2')->each(static fn (Crawler $title): string => \trim($title->text(''))),
        );
    }

    #[TestDox('Un code inconnu tombe sur la page « code inconnu », en 404')]
    public function testAnUnknownCodeGetsTheUnknownCodePage(): void
    {
        $this->client->request('GET', '/e/ZZZZZZ/desk/rankings');

        self::assertResponseStatusCodeSame(404);
    }

    #[TestDox("Sans session, la page renvoie vers l'entrée par code")]
    public function testWithoutASessionThePageSendsBackToTheCodeEntry(): void
    {
        $this->client->request('GET', $this->url());

        self::assertResponseRedirects('/j/'.$this->code);
    }

    #[TestDox('Un joueur sans le mot de passe du desk est renvoyé vers l\'entrée du staff')]
    public function testAPlayerWithoutTheDeskPasswordIsSentToTheStaffEntry(): void
    {
        $this->joins('Alice');

        $this->client->request('GET', $this->url());

        self::assertResponseRedirects('/e/'.$this->code.'/staff');
    }

    #[TestDox('Le classement des duels porte les joueurs, et la pénalité à côté des points')]
    public function testTheDuelRankingCarriesThePlayersAndThePenalty(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->settlesADuel();
        $this->penalises('Alice');

        $this->opensTheDesk();

        self::assertSelectorTextContains('#ranking-individual', 'Alice');
        self::assertSelectorTextContains('#ranking-individual', 'Bob');
        self::assertSelectorTextContains('#ranking-individual', '−3');
    }

    #[TestDox('Le classement des paris compte la mise encore en jeu comme une perte, et le dit')]
    public function testTheBetRankingCountsTheStakeInPlayAsALossAndSaysSo(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->joins('Chloé', 'spectator');
        $this->bets('Chloé', 'Alice', 10);

        $this->opensTheDesk();

        self::assertSelectorTextContains('#ranking-bettor', 'Chloé');
        self::assertSelectorTextContains('#ranking-bettor', '−10');
        self::assertAnySelectorTextContains('.card__note', 'Une mise encore en jeu est comptée comme une perte');
    }

    #[TestDox('Un classement encore vide dit pourquoi, au lieu de disparaître')]
    public function testAStillEmptyRankingSaysWhyInsteadOfVanishing(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');

        $this->opensTheDesk();

        self::assertSelectorTextContains('#ranking-teams', "Aucun match d'équipe réglé");
        self::assertSelectorTextContains('#ranking-creator', 'Aucun scrutin dépouillé');
    }

    #[TestDox('Avant le premier duel réglé, une phrase tient la place du total')]
    public function testBeforeTheFirstSettledDuelASentenceStandsInForTheTotal(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');

        $this->opensTheDesk();

        self::assertSelectorTextContains('#ranking-total', "Aucun duel réglé : le total s'ouvrira au premier verdict");
    }

    #[TestDox('Le total somme les quatre rangs, comptés parmi les seuls joueurs, et départage au rang des duels')]
    public function testTheTotalSumsTheFourRanksAmongPlayersOnly(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->joins('Chloé', 'spectator');
        $this->settlesADuel();
        $this->bets('Chloé', 'Alice', 5);
        $this->bets('Bob', 'Alice', 10, against: 'Chloé');

        $this->opensTheDesk();

        // Exemple travaillé à la main. Duels : Alice 1, Bob 2. Paris : Chloé
        // −5 devant Bob −10, mais Chloé regarde sans jouer et ne prend pas de
        // place, donc Bob y compte 1 ; Alice n'a pas parié et prend le dernier
        // rang attribué plus un, 2. Ni équipe ni scrutin : tout le monde 1.
        // Cinq partout, et le rang des duels donne la tête à Alice.
        self::assertSame(
            [
                ['1', 'Alice', '5', '1', '1', '2', '1'],
                ['2', 'Bob', '5', '2', '1', '1', '1'],
            ],
            $this->rowsOf('#ranking-total'),
        );
    }

    #[TestDox('Sous le total, deux notes : les rangs ne comptent que les joueurs, et la Cérémonie fait foi')]
    public function testUnderTheTotalTwoNotesSayWhoCountsAndWhatIsAwarded(): void
    {
        $this->opensTheDesk();

        self::assertAnySelectorTextContains('.card__note', 'Les rangs du total ne comptent que les joueurs');
        self::assertAnySelectorTextContains('.card__note', 'celui que la Cérémonie fige à son ouverture');
    }

    #[TestDox("La page dit l'heure à laquelle elle a lu les classements")]
    public function testThePageSaysWhenItReadTheRankings(): void
    {
        $this->opensTheDesk();

        self::assertMatchesRegularExpression(
            '/^Lus à \d{1,2} h \d{2}\. Recharge la page pour les remettre à jour\.$/u',
            \trim($this->client->getCrawler()->filter('.desk-rankings__read')->text('')),
        );
    }

    #[TestDox('Le total met en tête le joueur que la cérémonie couronne ensuite')]
    public function testTheTotalLeadsWithThePlayerTheCeremonyThenCrowns(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->joins('Chloé', 'spectator');
        $this->settlesADuel();
        $this->bets('Chloé', 'Alice', 5);
        $this->bets('Bob', 'Alice', 10, against: 'Chloé');

        $this->opensTheDesk();
        $desk = $this->rowsOf('#ranking-total');

        self::getContainer()->get(ComputeTitles::class)($this->event());

        $absolute = null;

        foreach (self::getContainer()->get(CeremonyReaderInterface::class)->titles($this->event()) as $title) {
            if ('absolute_champion' === $title->key) {
                $absolute = $title->winner();
            }
        }

        self::assertNotNull($absolute);
        self::assertSame($desk[0][1], $absolute->name);
        self::assertSame(\sprintf('somme %s · duels %s · équipe %s · paris %s · créateurs %s', ...\array_slice($desk[0], 2)), $absolute->detail);
    }

    /** Alice gagne le premier duel du tour 3–0. */
    private function settlesADuel(): void
    {
        $event = $this->event();

        self::startTheGame($event);
        $round = self::getContainer()->get(PublishRound::class)(
            $event,
            self::getContainer()->get(GenerateRound::class)($event),
        );
        $duel = $round->getDuels()[0];
        $recordLeg = self::getContainer()->get(RecordLeg::class);

        for ($leg = 0; $leg < $duel->getLegsToWin(); ++$leg) {
            $recordLeg($duel, $duel->getParticipantA(), null);
        }
    }

    /**
     * Une mise sur un marché « vainqueur » ouvert à la main entre `$on` et
     * `$against`, et laissé ouvert. Personne ne mise sur un marché dont il est
     * un camp.
     */
    private function bets(string $bettor, string $on, int $amount, string $against = 'Bob'): void
    {
        $event = $this->event();

        self::startTheGame($event);

        $market = self::getContainer()->get(OpenMarket::class)(
            $event,
            SubjectType::Duel,
            Uuid::v7(),
            MarketKind::Winner,
            [
                OutcomeDraft::player($on, $this->participant($on)->getId()),
                OutcomeDraft::player($against, $this->participant($against)->getId()),
            ],
        );

        foreach ($market->getOutcomes() as $outcome) {
            if ($on === $outcome->getLabel()) {
                self::getContainer()->get(PlaceBet::class)($this->participant($bettor), $outcome, $amount);

                return;
            }
        }

        self::fail(\sprintf('Le marché n\'a pas de camp « %s ».', $on));
    }

    /** La sanction de référence du commissaire, posée par le service réel. */
    private function penalises(string $nickname): void
    {
        $participant = $this->participant($nickname);

        self::getContainer()->get(ApplyPenalty::class)($participant, -3, 0, 'Match arrangé.', $participant);
    }

    /** Le téléphone du commissaire, un spectateur : il tient le desk sans jouer. */
    private function opensTheDesk(): void
    {
        $this->joins('Olive', 'spectator');
        $this->takesTheDesk();

        $this->client->request('GET', $this->url());

        self::assertResponseIsSuccessful();
    }

    private function event(): Event
    {
        $event = self::getContainer()->get(EventRepository::class)->findOneByJoinCode(JoinCode::fromString($this->code));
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

    /**
     * @return list<list<string>>
     */
    private function rowsOf(string $table): array
    {
        return $this->client->getCrawler()->filter($table.' tbody tr.ranking__row')->each(
            static fn (Crawler $row): array => $row->filter('td, th')->each(
                static fn (Crawler $cell): string => \trim($cell->text('')),
            ),
        );
    }

    private function url(): string
    {
        return '/e/'.$this->code.'/desk/rankings';
    }

    private function takesTheDesk(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/staff');
        $this->client->submitForm('Entrer comme commissaire', ['password' => self::PASSWORD]);
        $this->client->followRedirect();
    }

    private function joins(string $nickname, string $role = 'player'): void
    {
        // Chacun entre depuis son propre téléphone.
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
