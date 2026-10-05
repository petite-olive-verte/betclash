<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\OutcomeDraft;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Entity\Outcome;
use App\Module\Betting\Service\CloseMarket;
use App\Module\Betting\Service\OpenMarket;
use App\Module\Betting\Service\PlaceBet;
use App\Module\Betting\Service\SettleMarket;
use App\Module\Betting\Service\VoidMarket;
use App\Module\Core\Entity\Participant;
use App\Shared\Realtime\Topic;
use App\Tests\Support\Avatars;
use App\Tests\Support\SpyHub;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Uid\Uuid;

/**
 * Le moment « +26 » (#186, artboard « Joueur · Moment +26 ») : le règlement
 * d'un marché s'annonce en plein écran sur le téléphone de chaque parieur, et
 * de lui seul.
 */
final class SettlementMomentTest extends WebTestCase
{
    use StartsTheGame;

    private Market $market;

    protected function setUp(): void
    {
        self::createClient();
        SpyHub::forget();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $event = self::getContainer()->get(OlympiadeFixtures::class)->load();

        foreach (['Alice', 'Bob', 'Chloé', 'Dan'] as $nickname) {
            $this->joins($event->getJoinCode()->value, $nickname);
        }

        self::startTheGame($this->participant('Alice')->getEvent());

        $this->market = self::getContainer()->get(OpenMarket::class)(
            $this->participant('Alice')->getEvent(),
            SubjectType::Duel,
            Uuid::v7(),
            MarketKind::Winner,
            [
                OutcomeDraft::player('Alice', $this->participant('Alice')->getId()),
                OutcomeDraft::player('Bob', $this->participant('Bob')->getId()),
            ],
        );
    }

    #[TestDox('Le gagnant lit son net, la cote de fermeture et son nouveau solde ; le perdant, sa perte')]
    public function testTheWinnerAndTheLoserReadTheirMoment(): void
    {
        $placeBet = self::getContainer()->get(PlaceBet::class);
        $placeBet($this->participant('Chloé'), $this->outcome('Alice'), 10);
        $placeBet($this->participant('Dan'), $this->outcome('Bob'), 10);
        self::getContainer()->get(CloseMarket::class)($this->market);
        SpyHub::forget();

        self::getContainer()->get(SettleMarket::class)($this->market, $this->outcome('Alice'));

        // 15 contre 15 : Alice paie 30 / 15 = 2,00, soit 20 pour 10 misés.
        $chloe = $this->pushedTo('Chloé');
        self::assertStringContainsString('target="moment"', $chloe);
        self::assertStringContainsString('Marché réglé', $chloe);
        self::assertStringContainsString('@ 2,00', $chloe);
        self::assertStringContainsString('+10', $chloe);
        self::assertStringContainsString('Nouveau solde : 110 jetons', $chloe);

        $dan = $this->pushedTo('Dan');
        self::assertStringContainsString('−10', $dan);
        self::assertStringContainsString('moment__net--loss', $dan);
    }

    #[TestDox("Qui n'a pas misé ne reçoit rien")]
    public function testWhoDidNotBetReceivesNothing(): void
    {
        self::getContainer()->get(PlaceBet::class)($this->participant('Chloé'), $this->outcome('Alice'), 10);
        self::getContainer()->get(CloseMarket::class)($this->market);
        SpyHub::forget();

        self::getContainer()->get(SettleMarket::class)($this->market, $this->outcome('Alice'));

        self::assertStringNotContainsString('target="moment"', $this->pushedTo('Bob'));
        self::assertStringNotContainsString('target="moment"', $this->pushedTo('Alice'));
    }

    #[TestDox('Un marché annulé rend la mise, et le dit avec le motif')]
    public function testAVoidedMarketGivesTheStakeBack(): void
    {
        self::getContainer()->get(PlaceBet::class)($this->participant('Chloé'), $this->outcome('Alice'), 10);
        SpyHub::forget();

        self::getContainer()->get(VoidMarket::class)($this->market, 'Duel rejoué');

        $chloe = $this->pushedTo('Chloé');
        self::assertStringContainsString('Marché annulé', $chloe);
        self::assertStringContainsString('jetons rendus', $chloe);
        self::assertStringContainsString('Duel rejoué', $chloe);
        self::assertStringContainsString('Nouveau solde : 100 jetons', $chloe);
    }

    private function pushedTo(string $nickname): string
    {
        $participant = $this->participant($nickname);

        return \implode('', \array_map(
            static fn (Update $update): string => $update->getData(),
            SpyHub::on(Topic::participant($participant->getEvent()->getId(), $participant->getId())),
        ));
    }

    private function outcome(string $label): Outcome
    {
        foreach ($this->market->getOutcomes() as $outcome) {
            if ($label === $outcome->getLabel()) {
                return $outcome;
            }
        }

        self::fail('Aucun camp « '.$label.' ».');
    }

    private function participant(string $nickname): Participant
    {
        $participant = self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Participant::class)
            ->findOneBy(['nickname' => $nickname]);
        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }

    private function joins(string $code, string $nickname): void
    {
        $client = self::getClient();
        \assert(null !== $client);
        $client->getCookieJar()->clear();
        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();
        $client->request('GET', '/j/'.$code);
        $client->submitForm('Entrer dans la partie', ['nickname' => $nickname, 'avatar' => Avatars::next(), 'role' => 'player']);
    }
}
