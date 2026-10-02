<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Betting\Service\PlaceBet;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\EventRepository;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Service\GenerateRound;
use App\Module\Duels\Service\PublishRound;
use App\Module\Duels\Service\RecordLeg;
use App\Shared\Realtime\Topic;
use App\Tests\Support\Avatars;
use App\Tests\Support\SpyHub;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Ce que le mur reçoit sans qu'on le touche (MVP-18, doc/07-temps-reel.md).
 *
 * Deux mécaniques, et il faut les deux. Les **cotes** partent sur le canal du
 * marché, chirurgicales : elles bougent des centaines de fois dans un
 * week-end, et le contrôleur `odds` a besoin qu'on ne remplace que le tableau
 * pour poser sa flèche. Le **reste** — un tour publié, une manche saisie, un
 * verdict — repousse la vue entière sur `state` : c'est rare, et c'est ce qui
 * garantit que le mur ne peut pas se retrouver à moitié à jour.
 *
 * Ce qui compte autant que ce qui part : ce qui **ne** part **pas**. Aucun
 * ordre de rechargement, parce que trente téléphones écoutent les mêmes
 * canaux ; et aucune cote après le règlement, parce qu'il n'en reste plus.
 */
final class MasterRealtimeTest extends WebTestCase
{
    use StartsTheGame;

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
        }

        $this->joins('Zoé', 'spectator');
    }

    #[TestDox('Une mise pousse les cotes aux trois surfaces, chacune nommée par son marché')]
    public function testAStakePushesTheOddsToTheThreeSurfacesEachNamedByItsMarket(): void
    {
        $duel = $this->playedDuelOf($this->publishARound());
        $market = $this->marketOf($duel);
        SpyHub::forget();

        $this->betsOn($market, 'Zoé', 12);

        $published = SpyHub::on(Topic::market($this->event()->getId(), $market->getId()));
        self::assertCount(1, $published);

        $stream = $published[0]->getData();
        $id = $market->getId()->toRfc4122();

        // Un téléphone est abonné à *tous* les marchés de la partie par
        // gabarit d'URI : sans identifiant dans la cible, la mise du duel d'à
        // côté remplacerait le tableau qu'il regarde.
        self::assertStringContainsString('target="market-odds-'.$id.'"', $stream);
        self::assertStringContainsString('target="master-card-market-'.$id.'"', $stream);
        self::assertStringContainsString('target="master-duel-market-'.$id.'"', $stream);
    }

    #[TestDox('La fermeture du marché fige les cotes et pose le badge')]
    public function testClosingTheMarketFreezesTheOddsAndSetsTheBadge(): void
    {
        $duel = $this->playedDuelOf($this->publishARound());
        $market = $this->marketOf($duel);
        $this->betsOn($market, 'Zoé', 12);
        SpyHub::forget();

        // Le coup d'envoi ferme le guichet : les mises sont encore posées, donc
        // ce sont les vraies cotes de fermeture qui partent.
        self::getContainer()->get(RecordLeg::class)($duel, $duel->getParticipantA(), null);

        $stream = $this->lastOn(Topic::market($this->event()->getId(), $market->getId()));

        // Le mur ne dit pas « en cours » comme le téléphone : la salle a le
        // score sous les yeux, ce qu'elle doit comprendre est qu'il est trop
        // tard pour miser (récit 10).
        self::assertStringContainsString('Paris fermés', $stream);
        self::assertStringContainsString('master-odds__camp', $stream);
    }

    #[TestDox("Le règlement ne pousse aucune cote : il n'en reste plus")]
    public function testTheSettlementPushesNoOdds(): void
    {
        $duel = $this->playedDuelOf($this->publishARound());
        $market = $this->marketOf($duel);
        $this->betsOn($market, 'Zoé', 12);
        SpyHub::forget();

        $this->settle($duel);

        $stream = $this->lastOn(Topic::market($this->event()->getId(), $market->getId()));

        // Une cagnotte est la somme des mises encore posées ; réglée, il n'en
        // reste que l'amorce de la maison, et « 2,00 » serait un mensonge —
        // sur le mur comme sur les téléphones restés ouverts.
        self::assertStringNotContainsString('master-odds__camp', $stream);
        // Ni au mur, ni au téléphone : la tuile du joueur n'est plus poussée
        // du tout, ce qui lui laisse la dernière cote vraie — celle de la
        // fermeture — plutôt que de l'écraser.
        self::assertStringNotContainsString('target="market-odds-', $stream);
        self::assertStringContainsString('parieur', $stream);
    }

    #[TestDox('Une manche saisie repousse la vue du mur, sans recharger la salle')]
    public function testARecordedLegPushesTheWallViewWithoutReloadingTheRoom(): void
    {
        $duel = $this->playedDuelOf($this->publishARound());
        SpyHub::forget();

        self::getContainer()->get(RecordLeg::class)($duel, $duel->getParticipantA(), null);

        $stream = $this->lastOn(Topic::state($this->event()->getId()));

        self::assertStringContainsString('<turbo-stream action="replace" target="master-view">', $stream);
        self::assertStringNotContainsString('action="refresh"', $stream);
    }

    #[TestDox('Un tour publié arrive tout seul sur le mur')]
    public function testAPublishedRoundArrivesOnTheWallByItself(): void
    {
        SpyHub::forget();

        $this->publishARound();

        self::assertNotSame([], SpyHub::on(Topic::state($this->event()->getId())));
    }

    #[TestDox('Le verdict reprend le mur au classement, et ce qui part porte ses points')]
    public function testTheVerdictTakesTheWallBackFromTheRankingAndPushesItsPoints(): void
    {
        $duel = $this->playedDuelOf($this->publishARound());
        // Le coup d'envoi emmène le mur sur le duel (#97), et le commissaire
        // remet le classement par-dessus : son choix tient jusqu'au fait
        // suivant.
        self::getContainer()->get(RecordLeg::class)($duel, $duel->getParticipantA(), null);
        $this->project();
        SpyHub::forget();

        $this->settle($duel);

        // Le verdict est le fait suivant : il reprend le mur pour montrer le
        // vainqueur (#146). Ce qui part en dernier doit donc porter les points
        // du verdict, et non ceux d'avant.
        $stream = $this->lastOn(Topic::state($this->event()->getId()));

        self::assertStringContainsString('master-duel-'.$duel->getId()->toRfc4122(), $stream);
        self::assertStringContainsString($duel->getParticipantA()->getNickname(), $stream);
        self::assertStringContainsString('Vainqueur', $stream);
    }

    /** Le mur est posé sur le classement, comme le desk le ferait. */
    private function project(): void
    {
        $event = $this->event();
        $event->project(\App\Module\Core\Domain\MasterView::Ranking);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
    }

    private function lastOn(string $topic): string
    {
        $published = SpyHub::on($topic);

        self::assertNotSame([], $published, \sprintf('Rien n\'a été publié sur %s.', $topic));

        return $published[\count($published) - 1]->getData();
    }

    private function settle(Duel $duel): void
    {
        $recordLeg = self::getContainer()->get(RecordLeg::class);

        while (!$duel->isDecided()) {
            $recordLeg($duel, $duel->getParticipantA(), null);
        }
    }

    private function betsOn(Market $market, string $nickname, int $amount): void
    {
        self::getContainer()->get(PlaceBet::class)(
            $this->participant($nickname),
            $market->getOutcomes()[0],
            $amount,
        );
    }

    private function marketOf(Duel $duel): Market
    {
        $market = self::getContainer()->get(MarketRepository::class)
            ->findOneBySubject(SubjectType::Duel, $duel->getId(), MarketKind::Winner);

        self::assertInstanceOf(Market::class, $market);

        return $market;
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

        // La salle est au complet : le commissaire lance la partie, sans quoi
        // il n'y a ni tour ni marché (MVP-19b, #96).
        self::startTheGame($event);

        return self::getContainer()->get(PublishRound::class)(
            $event,
            self::getContainer()->get(GenerateRound::class)($event),
        );
    }

    private function event(): Event
    {
        $event = self::getContainer()->get(EventRepository::class)->findOneBy(['joinCode' => $this->code]);

        self::assertInstanceOf(Event::class, $event);

        return $event;
    }

    private function participant(string $nickname): Participant
    {
        $participant = self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Participant::class)
            ->findOneBy(['nicknameKey' => Nickname::fromString($nickname)->key]);

        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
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
