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
use App\Module\Betting\Service\SettleMarket;
use App\Module\Betting\Service\Wallet;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Entity\Participant;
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
use Symfony\Component\Uid\Uuid;

/**
 * La page marché vue du téléphone (MVP-11, artboards « Joueur · Marché
 * ouvert », « Ticket erreur », « Marché fermé », « Marché, mon duel »).
 *
 * Les règles de la mise ont déjà leurs tests dans `PlaceBetTest` : ici, on
 * vérifie ce que l'écran en fait — ce qu'il montre, ce qu'il refuse d'offrir,
 * et ce qu'il repousse à la salle.
 *
 * Chloé est la parieuse ; Alice et Bob tiennent le duel.
 */
final class MarketPageTest extends WebTestCase
{
    use StartsTheGame;

    private KernelBrowser $client;

    private string $code;

    private Uuid $eventId;

    private Uuid $marketId;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        SpyHub::forget();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $event = self::getContainer()->get(OlympiadeFixtures::class)->load();
        $this->code = $event->getJoinCode()->value;
        $this->eventId = $event->getId();

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();

        $this->joins('Alice');
        $this->client->getCookieJar()->clear();
        $this->joins('Bob');
        $this->client->getCookieJar()->clear();

        // Le téléphone qui reste en main pour toute la suite est celui de Chloé.
        $this->joins('Chloé');

        // Aucun guichet n'ouvre avant le lancement (MVP-19b, #96).
        self::startTheGameOf($this->code);

        $this->marketId = $this->open('Alice', 'Bob');
    }

    #[TestDox('Un téléphone qui n\'est pas de la partie est renvoyé à l\'entrée')]
    public function testAPhoneThatIsNotInTheGameIsSentBackToTheDoor(): void
    {
        $this->client->getCookieJar()->clear();

        $this->client->request('GET', $this->url());

        self::assertResponseRedirects('/j/'.$this->code);
    }

    #[TestDox('Un code de partie inconnu ne mène à aucun marché')]
    public function testAnUnknownJoinCodeLeadsToNoMarket(): void
    {
        $this->client->request('GET', '/e/AUHASARD/market/'.$this->marketId->toRfc4122());

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSelectorTextContains('.header__title', 'Code inconnu');
    }

    #[TestDox("Un marché qui n'existe pas est introuvable, pas interdit")]
    public function testAMarketThatDoesNotExistIsNotFoundRatherThanForbidden(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/market/'.Uuid::v7()->toRfc4122());

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSelectorTextContains('.header__title', 'Marché introuvable');
    }

    #[TestDox('La page ouverte porte les deux camps, leurs cotes et leurs parts')]
    public function testTheOpenPageCarriesBothOutcomesTheirOddsAndTheirShares(): void
    {
        $crawler = $this->client->request('GET', $this->url());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.market__duel', 'Alice — Bob');
        self::assertSelectorTextContains('.badge', 'Paris ouverts');

        // Deux camps, à parts égales : l'amorce de la maison, +5 sur chacun.
        self::assertCount(2, $crawler->filter('#market-odds-'.$this->marketId->toRfc4122().' .camp'));
        self::assertSelectorTextContains('.board__pool-value', '10 jetons');

        $parts = $crawler->filter('.camp__share')->each(static fn ($node): string => $node->text());
        self::assertSame(['50 % des jetons', '50 % des jetons'], $parts);

        // La cagnotte de Chloé et son plafond du jour : 100 jetons, 20 au plus.
        self::assertSelectorTextContains('.wallet', '100');
        self::assertSelectorTextContains('.slip__line-value', '20 jetons max');
    }

    #[TestDox("L'écran écoute le canal de son marché")]
    public function testTheScreenListensToItsMarketChannel(): void
    {
        $crawler = $this->client->request('GET', $this->url());

        $listened = \json_decode(
            (string) $crawler->filter('[data-controller~="symfony--ux-turbo--mercure-turbo-stream"]')
                ->attr('data-symfony--ux-turbo--mercure-turbo-stream-topics-value'),
            true,
            512,
            \JSON_THROW_ON_ERROR,
        );

        // Les canaux de la partie, plus le sien — et le gabarit du marché en
        // fait partie, sans qu'on ait à nommer chaque duel ouvert.
        self::assertSame([
            ...Topic::publicSelectors($this->eventId),
            Topic::participant($this->eventId, $this->participant('Chloé')->getId()),
        ], $listened);
    }

    #[TestDox('Miser depuis le formulaire débite la cagnotte et inscrit la mise')]
    public function testStakingFromTheFormDebitsTheWalletAndRecordsTheBet(): void
    {
        $this->client->request('GET', $this->url());
        $this->client->submitForm('Miser', ['outcome' => $this->outcomeId('Alice'), 'amount' => 10]);

        // Poste-redirection-lecture : on ne remise pas en rechargeant.
        self::assertResponseRedirects($this->url());
        $this->client->followRedirect();

        self::assertSelectorTextContains('.wallet', '90');
        self::assertSelectorTextContains('.mine__row', '10 sur Alice');
        self::assertSelectorTextContains('.board__pool-value', '20 jetons');

        // 15 sur 20 pour Alice : sa cote tombe, celle de Bob monte.
        $cotes = $this->client->getCrawler()->filter('.camp__odds')->each(static fn ($node): string => \trim($node->text()));
        self::assertSame(['1,33', '4,00'], $cotes);
    }

    #[TestDox('Une mise repousse le tableau des cotes à toute la salle')]
    public function testAStakePushesTheOddsBoardToTheWholeRoom(): void
    {
        $this->client->request('GET', $this->url());
        $this->client->submitForm('Miser', ['outcome' => $this->outcomeId('Alice'), 'amount' => 10]);

        $published = SpyHub::on(Topic::market($this->eventId, $this->marketId));

        self::assertCount(1, $published);
        self::assertFalse($published[0]->isPrivate());

        $stream = $published[0]->getData();

        // La cible porte l'identifiant du marché : un téléphone est abonné à
        // tous les marchés de la partie par gabarit d'URI, et sans lui la mise
        // du duel d'à côté remplacerait le tableau qu'il regarde (MVP-18).
        self::assertStringContainsString(
            '<turbo-stream action="replace" target="market-odds-'.$this->marketId->toRfc4122().'">',
            $stream,
        );
        self::assertStringContainsString('20 jetons', $stream);
        // Rien de personnel ne part sur un canal que toute la salle écoute.
        self::assertStringNotContainsString('Mes mises', $stream);
        self::assertStringNotContainsString('csrf', $stream);
    }

    #[TestDox('Un refus re-rend la page avec son motif, sans perdre la saisie')]
    public function testARefusalRerendersThePageWithItsReasonWithoutLosingTheInput(): void
    {
        $this->client->request('GET', $this->url());
        $this->client->submitForm('Miser', ['outcome' => $this->outcomeId('Alice'), 'amount' => 21]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.slip__error', 'plafond');
        self::assertSame('21', $this->client->getCrawler()->filter('.slip__input')->attr('value'));
        self::assertSelectorNotExists('.mine__row');
    }

    #[TestDox('Un formulaire sans jeton valide ne mise pas')]
    public function testAFormWithoutAValidTokenDoesNotStake(): void
    {
        $this->client->request('POST', $this->url().'/bet', [
            'outcome' => $this->outcomeId('Alice'),
            'amount' => 10,
            '_csrf_token' => 'au-hasard',
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.slip__error', 'expiré');
        self::assertSelectorTextContains('.wallet', '100');
    }

    #[TestDox('Retirer sa mise la rend, et la sort de la cagnotte')]
    public function testWithdrawingABetGivesItBackAndTakesItOutOfThePool(): void
    {
        $this->client->request('GET', $this->url());
        $this->client->submitForm('Miser', ['outcome' => $this->outcomeId('Alice'), 'amount' => 10]);
        $this->client->followRedirect();

        $this->client->submitForm('Retirer');
        self::assertResponseRedirects($this->url());
        $this->client->followRedirect();

        self::assertSelectorTextContains('.wallet', '100');
        self::assertSelectorTextContains('.board__pool-value', '10 jetons');
        self::assertSelectorTextContains('.mine__status', 'retirée');
        self::assertSelectorNotExists('.mine__withdraw');
    }

    #[TestDox("On ne retire pas la mise d'un autre marché")]
    public function testABetFromAnotherMarketIsNotWithdrawn(): void
    {
        $autre = $this->open('Alice', 'Bob');

        $this->client->request('GET', $this->url($autre));
        $this->client->submitForm('Miser', ['outcome' => $this->outcomeId('Alice', $autre), 'amount' => 10]);
        $this->client->followRedirect();

        $mise = $this->client->getCrawler()->filter('.mine__row input[name="bet"]')->attr('value');
        $jeton = $this->client->getCrawler()->filter('.mine__row input[name="_csrf_token"]')->attr('value');

        // La même mise, présentée au marché voisin.
        $this->client->request('POST', $this->url().'/withdraw', ['bet' => $mise, '_csrf_token' => $jeton]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.slip__error', 'pas ta mise');
        self::assertSame(90, $this->balance('Chloé'));
    }

    #[TestDox('Avant toute mise, les deux camps sont offerts')]
    public function testBeforeAnyStakeBothCampsAreOffered(): void
    {
        $crawler = $this->client->request('GET', $this->url());

        self::assertCount(0, $crawler->filter('.slip__camps .segment__radio[disabled]'));
        self::assertSelectorNotExists('.slip__locked');
    }

    #[TestDox("Une fois un camp tenu, l'autre est verrouillé sur le bulletin")]
    public function testOnceACampIsBackedTheOtherIsLockedOnTheSlip(): void
    {
        $this->client->request('GET', $this->url());
        $this->client->submitForm('Miser', ['outcome' => $this->outcomeId('Alice'), 'amount' => 10]);
        $crawler = $this->client->followRedirect();

        // Le camp tenu arrive coché — c'est le seul qu'elle peut jouer — et
        // l'autre est hors d'atteinte avant qu'elle n'essaie (MVP-10b).
        self::assertNotNull($crawler->filter('#camp-'.$this->outcomeId('Alice'))->attr('checked'));
        self::assertNotNull($crawler->filter('#camp-'.$this->outcomeId('Bob'))->attr('disabled'));
        self::assertNull($crawler->filter('#camp-'.$this->outcomeId('Alice'))->attr('disabled'));
        self::assertSelectorTextContains('.slip__locked', 'Tu as déjà misé sur Alice. Retire ta mise pour changer de camp.');
    }

    #[TestDox("Le camp interdit posté malgré l'écran est refusé, et la page garde le bon camp coché")]
    public function testTheForbiddenCampPostedAnywayIsRefused(): void
    {
        $this->client->request('GET', $this->url());
        $this->client->submitForm('Miser', ['outcome' => $this->outcomeId('Alice'), 'amount' => 10]);
        $crawler = $this->client->followRedirect();

        // Le navigateur n'envoie pas un champ désactivé : ce chemin-là ne
        // s'atteint qu'à la main, et c'est bien pour lui que la garde existe.
        $this->client->request('POST', $this->url().'/bet', [
            'outcome' => $this->outcomeId('Bob'),
            'amount' => 5,
            '_csrf_token' => $crawler->filter('.slip input[name="_csrf_token"]')->attr('value'),
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.slip__error', 'Tu as déjà misé sur Alice');
        self::assertSame(90, $this->balance('Chloé'));

        // La saisie rejouée désigne un camp verrouillé : la page ne la coche
        // pas, sinon la soumission suivante ne porterait plus aucun camp.
        $refused = $this->client->getCrawler();
        self::assertNotNull($refused->filter('#camp-'.$this->outcomeId('Alice'))->attr('checked'));
        self::assertNull($refused->filter('#camp-'.$this->outcomeId('Bob'))->attr('checked'));
    }

    #[TestDox("Un refus d'une autre nature ne fait pas disparaître le camp tenu")]
    public function testARefusalOfAnotherKindDoesNotHideTheBackedCamp(): void
    {
        $this->client->request('GET', $this->url());
        $this->client->submitForm('Miser', ['outcome' => $this->outcomeId('Alice'), 'amount' => 10]);
        $this->client->followRedirect();

        // Au-delà du plafond : le refus parle d'argent, et le camp tenu reste
        // dit — c'est lui qui explique pourquoi Bob est verrouillé.
        $this->client->submitForm('Miser', ['outcome' => $this->outcomeId('Alice'), 'amount' => 50]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.slip__error', 'plafond');
        self::assertSelectorTextContains('.slip__locked', 'Tu as déjà misé sur Alice');
    }

    #[TestDox("Un camp qui n'est pas du marché ne coche rien de travers")]
    public function testACampThatIsNotOfThisMarketChecksNothingSideways(): void
    {
        $crawler = $this->client->request('GET', $this->url());

        $this->client->request('POST', $this->url().'/bet', [
            'outcome' => Uuid::v7()->toRfc4122(),
            'amount' => 10,
            '_csrf_token' => $crawler->filter('.slip input[name="_csrf_token"]')->attr('value'),
        ]);

        self::assertSelectorTextContains('.slip__error', 'Choisis un camp');

        // La saisie rejouée ne désigne aucun camp du tableau : le bulletin
        // revient sur le premier, pas sur rien du tout.
        $refused = $this->client->getCrawler();
        self::assertNotNull($refused->filter('#camp-'.$this->outcomeId('Alice'))->attr('checked'));
    }

    #[TestDox('Un joueur du duel voit les cotes mais pas le formulaire')]
    public function testAPlayerOfTheDuelSeesTheOddsButNotTheForm(): void
    {
        $mien = $this->open('Chloé', 'Bob');

        $crawler = $this->client->request('GET', $this->url($mien));

        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('.camp'));
        self::assertSelectorNotExists('.slip');
        self::assertSelectorExists('.board-holder--mine');
        self::assertSelectorTextContains('.card__note', 'Tu ne paries pas sur ton propre duel');
    }

    #[TestDox('Un marché fermé garde ses cotes et retire tout geste')]
    public function testAClosedMarketKeepsItsOddsAndRemovesEveryGesture(): void
    {
        $this->client->request('GET', $this->url());
        $this->client->submitForm('Miser', ['outcome' => $this->outcomeId('Alice'), 'amount' => 10]);
        $this->client->followRedirect();

        self::getContainer()->get(CloseMarket::class)($this->market());

        $crawler = $this->client->request('GET', $this->url());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.badge', 'En cours');
        self::assertSelectorTextContains('.band', 'Paris fermés');
        self::assertCount(2, $crawler->filter('.camp'));
        self::assertSelectorNotExists('.slip');
        self::assertSelectorNotExists('.mine__withdraw');
        // La mise reste lisible, avec ce qu'elle rapporterait.
        self::assertSelectorTextContains('.mine__gain', 'gain potentiel 14');
    }

    #[TestDox('Toucher une tuile, c\'est choisir son camp : la tuile est le libellé du bouton du ticket')]
    public function testTheTileIsTheLabelOfItsCamp(): void
    {
        $crawler = $this->client->request('GET', $this->url());
        $alice = $this->outcomeId('Alice');

        self::assertCount(1, $crawler->filter('label.camp[for="camp-'.$alice.'"]'));
        self::assertCount(1, $crawler->filter('details.slip input#camp-'.$alice));
        self::assertSelectorTextContains('.slip__summary', '1 sélection · Alice @ 2,00');
    }

    #[TestDox('Le ticket dit le gain potentiel, la perte, et le solde après la mise')]
    public function testTheTicketTellsTheGainTheLossAndTheBalanceAfter(): void
    {
        $this->client->request('GET', $this->url());

        // Amorce de 5 par camp, et les 10 du ticket comptés dans la cagnotte
        // d'Alice : ceil(10 × 20 / 15) = 14.
        self::assertSelectorTextSame('[data-slip-target="potential"]', '14');
        self::assertSelectorTextSame('.slip__loss', 'Si Alice perd : −10 jetons');
        self::assertSelectorTextSame('[data-slip-target="after"]', '90');
        self::assertSelectorTextSame('[data-slip-target="submit"]', 'Miser 10');
    }

    #[TestDox('Un marché fermé dit la mise à la cote de fermeture')]
    public function testAClosedMarketTellsTheStakeAtTheClosingOdds(): void
    {
        $this->bets('Alice', 10);
        self::getContainer()->get(CloseMarket::class)($this->market());

        $this->client->request('GET', $this->url());

        // Placée à 2,00, la mise se relit à la cote qui la réglera : 20 / 15.
        self::assertSelectorTextContains('.mine__what', 'Ta mise : 10 sur Alice @ 1,33');
        self::assertSelectorNotExists('.board__pool');
    }

    #[TestDox('Un marché réglé garde sa cote de fermeture, et dit ce que la mise a rapporté')]
    public function testASettledMarketKeepsItsClosingOddsAndTellsTheResult(): void
    {
        $this->bets('Alice', 10);
        $market = $this->market();
        self::getContainer()->get(CloseMarket::class)($market);
        self::getContainer()->get(SettleMarket::class)($market, $this->outcome('Alice'));

        $this->client->request('GET', $this->url());

        // Sans relire les mises gagnées et perdues, il ne resterait que
        // l'amorce, et la tuile afficherait 2,00.
        self::assertSelectorTextContains('.camp--winner .camp__odds', '1,33');
        self::assertSelectorTextContains('.camp--winner', 'cote de fermeture');
        self::assertSelectorTextContains('.mine--result', 'Mise 10 sur Alice @ 1,33');
        self::assertSelectorTextContains('.mine--result .mine__gain', '+4 jetons');
        self::assertSelectorTextContains('.mine__note', 'Gain 14 − mise 10');
        self::assertSelectorTextContains('.market__summary', '1 parieur payé · +14 jetons distribués');
    }

    #[TestDox('Le fil « Sur ce duel » dit les dernières mises, et suit la salle')]
    public function testTheFeedTellsTheLastStakesAndFollowsTheRoom(): void
    {
        $this->client->request('GET', $this->url());
        self::assertSelectorNotExists('.feed__item');

        SpyHub::forget();
        $this->bets('Alice', 10);

        self::assertSelectorTextContains('.feed__item', 'Chloé mise 10 sur Alice');
        self::assertSelectorTextContains('.feed__when', 'il y a');

        $pushed = \implode('', \array_map(
            static fn ($update): string => $update->getData(),
            SpyHub::on(Topic::market($this->eventId, $this->marketId)),
        ));
        self::assertStringContainsString('target="market-feed-'.$this->marketId->toRfc4122().'"', $pushed);
        self::assertStringContainsString('Chloé mise 10 sur Alice', $pushed);
    }

    #[TestDox('Sur son propre duel, le joueur est renvoyé vers « ton duel »')]
    public function testOnTheirOwnDuelThePlayerIsSentToTheirDuel(): void
    {
        $this->client->request('GET', $this->url($this->open('Chloé', 'Bob')));

        self::assertSelectorExists('.card__note a[href="/e/'.$this->code.'"]');
    }

    /** Un marché `winner` entre deux pseudos déjà entrés dans la partie. */
    private function open(string $left, string $right): Uuid
    {
        $market = self::getContainer()->get(OpenMarket::class)(
            $this->participant($left)->getEvent(),
            SubjectType::Duel,
            Uuid::v7(),
            MarketKind::Winner,
            [
                OutcomeDraft::player($left, $this->participant($left)->getId()),
                OutcomeDraft::player($right, $this->participant($right)->getId()),
            ],
        );

        return $market->getId();
    }

    private function url(?Uuid $market = null): string
    {
        return '/e/'.$this->code.'/market/'.($market ?? $this->marketId)->toRfc4122();
    }

    private function market(?Uuid $id = null): Market
    {
        $market = self::getContainer()->get(EntityManagerInterface::class)
            ->find(Market::class, $id ?? $this->marketId);

        self::assertInstanceOf(Market::class, $market);

        return $market;
    }

    private function outcomeId(string $label, ?Uuid $market = null): string
    {
        foreach ($this->market($market)->getOutcomes() as $outcome) {
            if ($label === $outcome->getLabel()) {
                return $outcome->getId()->toRfc4122();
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

    private function balance(string $nickname): int
    {
        return self::getContainer()->get(Wallet::class)->balance($this->participant($nickname));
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

        self::assertResponseIsSuccessful();
    }

    /** Chloé mise depuis le ticket, et le téléphone suit la redirection. */
    private function bets(string $camp, int $amount): void
    {
        $this->client->request('GET', $this->url());
        $this->client->submitForm('Miser 10', ['outcome' => $this->outcomeId($camp), 'amount' => $amount]);
        $this->client->followRedirect();

        self::assertResponseIsSuccessful();
    }

    private function outcome(string $label): Outcome
    {
        foreach ($this->market()->getOutcomes() as $outcome) {
            if ($label === $outcome->getLabel()) {
                return $outcome;
            }
        }

        self::fail(\sprintf('Le marché n\'a pas de camp « %s ».', $label));
    }
}
