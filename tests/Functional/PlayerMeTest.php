<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\OutcomeDraft;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Entity\Outcome;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Service\OpenMarket;
use App\Module\Betting\Service\PlaceBet;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Entity\Participant;
use App\Module\Duels\Service\GenerateRound;
use App\Module\Duels\Service\PublishRound;
use App\Module\Duels\Service\RecordLeg;
use App\Tests\Support\ChoosesTheGameOfTheRound;
use App\Tests\Support\SpyHub;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Uid\Uuid;

/**
 * La page « Moi » du téléphone (MVP-17, artboard « Joueur · Moi »).
 *
 * Deux économies au même endroit, sans les mélanger : le terrain — points,
 * rang, duels — et la cagnotte — jetons, paris. Ce qu'on vérifie ici est
 * qu'elles y sont toutes les deux, et que les listes vides disent pourquoi
 * elles le sont.
 */
final class PlayerMeTest extends WebTestCase
{
    use ChoosesTheGameOfTheRound;

    use StartsTheGame;

    private KernelBrowser $client;

    private string $code;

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

        $this->code = self::getContainer()->get(OlympiadeFixtures::class)->load()->getJoinCode()->value;

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();
    }

    #[TestDox("Sans session, « Moi » renvoie vers l'entrée par code")]
    public function testWithoutASessionMeSendsBackToTheCodeEntry(): void
    {
        $this->client->request('GET', $this->url());

        self::assertResponseRedirects('/j/'.$this->code);
    }

    #[TestDox('Ma cagnotte de départ est affichée')]
    public function testMyStartingWalletIsShown(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');

        $this->opens('Alice');

        self::assertSelectorTextContains('#me-wallet', '100');
    }

    #[TestDox('Mon rang et mes points arrivent avec le premier verdict')]
    public function testMyRankAndPointsComeWithTheFirstVerdict(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->settleADuel();

        $this->opens('Alice');

        self::assertSelectorTextContains('#me-terrain', '4 pt');
        self::assertSelectorTextContains('#me-terrain', '1');
    }

    #[TestDox('Mes duels passés portent leur score et leurs points')]
    public function testMyPastDuelsCarryTheirScoreAndPoints(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->settleADuel();

        $this->opens('Alice');

        self::assertSelectorTextContains('#me-duels', 'Bob');
        self::assertSelectorTextContains('#me-duels', '2–0');
        self::assertSelectorTextContains('#me-duels', '+4 pt');
    }

    #[TestDox('Mes paris portent leur montant et leur état')]
    public function testMyBetsCarryTheirAmountAndState(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->joins('Chloé', 'spectator');
        $this->bets('Chloé', 'Alice', 10);

        $this->opens('Chloé');

        self::assertSelectorTextContains('#me-bets', 'Alice');
        self::assertSelectorTextContains('#me-bets', '10');
        self::assertSelectorTextContains('#me-bets', 'en jeu');
    }

    #[TestDox('Sans rien avoir fait, chaque liste dit pourquoi elle est vide')]
    public function testWithoutHavingDoneAnythingEachListSaysWhyItIsEmpty(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');

        $this->opens('Alice');

        self::assertSelectorTextContains('#me-duels', 'Ton premier duel');
        self::assertSelectorTextContains('#me-bets', 'Tu n\'as pas encore parié');
    }

    private function settleADuel(): void
    {
        $event = $this->participant('Alice')->getEvent();

        // La salle est au complet : le commissaire lance la partie, sans quoi
        // il n'y a ni tour ni marché (MVP-19b, #96).
        self::startTheGame($event);
        $round = self::getContainer()->get(PublishRound::class)(
            $event,
            self::getContainer()->get(GenerateRound::class)($event, self::nextGameId($event)),
        );
        $duel = $round->getDuels()[0];
        $recordLeg = self::getContainer()->get(RecordLeg::class);

        for ($leg = 0; $leg < $duel->getLegsToWin(); ++$leg) {
            // Alice gagne, quel que soit le camp que l'appariement lui a donné.
            $recordLeg($duel, $this->participant('Alice'), null);
        }
    }

    private function bets(string $bettor, string $on, int $amount): void
    {
        // Aucun guichet n'ouvre avant le lancement (MVP-19b, #96).
        self::startTheGame($this->participant($on)->getEvent());

        $market = self::getContainer()->get(OpenMarket::class)(
            $this->participant($on)->getEvent(),
            SubjectType::Duel,
            Uuid::v7(),
            MarketKind::Winner,
            [
                OutcomeDraft::player($on, $this->participant($on)->getId()),
                OutcomeDraft::player('Bob', $this->participant('Bob')->getId()),
            ],
        );

        self::getContainer()->get(PlaceBet::class)(
            $this->participant($bettor),
            $this->outcomeOf($market, $on),
            $amount,
        );
    }

    private function outcomeOf(Market $market, string $label): Outcome
    {
        foreach ($market->getOutcomes() as $outcome) {
            if ($label === $outcome->getLabel()) {
                return $outcome;
            }
        }

        self::fail(\sprintf('Le marché n\'a pas de camp « %s ».', $label));
    }

    private function participant(string $nickname): Participant
    {
        $participant = self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Participant::class)
            ->findOneBy(['nicknameKey' => Nickname::fromString($nickname)->key]);

        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }

    private function url(): string
    {
        return '/e/'.$this->code.'/me';
    }

    private function opens(string $nickname): void
    {
        $jar = $this->client->getCookieJar();
        $jar->clear();

        foreach ($this->phones[$nickname] as $cookie) {
            $jar->set($cookie);
        }

        $this->client->request('GET', $this->url());

        self::assertResponseIsSuccessful();
    }

    private function joins(string $nickname, string $role = 'player'): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'nickname' => $nickname,
            'avatar' => 'renard',
            'role' => $role,
        ]);
        $this->client->followRedirect();

        self::assertResponseIsSuccessful();

        $this->phones[$nickname] = $this->client->getCookieJar()->all();
    }
}
