<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Module\Core\Domain\EmailAddress;
use App\Module\Core\Entity\User;
use App\Module\Core\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email;

/**
 * L'organisateur se connecte par lien magique (#169) : une adresse, un e-mail,
 * un lien qui ne sert qu'une fois et pas plus d'un quart d'heure.
 */
final class OrganizerLoginTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        // Les limiteurs survivent au processus : chaque cas repart de zéro.
        foreach (['camille@exemple.fr', 'inscrite@exemple.fr', 'inconnue@exemple.fr'] as $address) {
            self::getContainer()->get('limiter.organizer_login_link')->create($address)->reset();
        }
        self::getContainer()->get('limiter.organizer_login_link_ip')->create('127.0.0.1')->reset();
    }

    #[TestDox("L'e-mail de connexion reprend la maquette : « Te revoilà », l'adresse, un bouton et le lien en clair")]
    public function testTheLoginEmailFollowsTheMockup(): void
    {
        $this->asksForALink('camille@exemple.fr');

        $email = self::getMailerMessage();
        \assert($email instanceof Email);
        self::assertSame('Ton lien de connexion BetClash', $email->getSubject());
        $link = $this->linkIn($email);
        $html = new Crawler((string) $email->getHtmlBody());

        self::assertSame('Te revoilà', $html->filter('title')->text());
        self::assertStringContainsString('camille@exemple.fr', $html->filter('b')->text());
        self::assertSame($link, $html->selectLink('Me connecter')->attr('href'));
        // Le lien en clair, pour le client qui n'affiche pas le bouton (#211).
        self::assertSame($link, $html->selectLink($link)->attr('href'));
        self::assertStringContainsString($link, (string) $email->getTextBody());
    }

    #[TestDox("Demander un lien envoie à l'adresse un e-mail qui porte le lien de connexion")]
    public function testAskingForALinkSendsAnEmailCarryingTheLoginLink(): void
    {
        $this->asksForALink('Camille@Exemple.fr');

        self::assertResponseRedirects('/connexion/envoye');
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        \assert($email instanceof Email);
        self::assertEmailAddressContains($email, 'To', 'camille@exemple.fr');
        $link = $this->linkIn($email);
        self::assertStringContainsString('/connexion/verifier?', $link);
        \parse_str((string) \parse_url($link, \PHP_URL_QUERY), $query);
        self::assertSame('camille@exemple.fr', $query['user'] ?? null);
        self::assertNotEmpty($query['hash'] ?? null);
        self::assertGreaterThan(\time() + 14 * 60, (int) ($query['expires'] ?? 0));

        $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'Regarde tes e-mails');
        self::assertSelectorTextContains('main', 'camille@exemple.fr');
    }

    #[TestDox("Une adresse sans compte reçoit la même réponse qu'une adresse inscrite")]
    public function testAnAddressWithoutAnAccountGetsTheSameAnswerAsARegisteredOne(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new User(EmailAddress::fromString('inscrite@exemple.fr')));
        $entityManager->flush();

        $this->asksForALink('inscrite@exemple.fr');
        $registered = [$this->client->getResponse()->getStatusCode(), $this->client->getResponse()->headers->get('Location')];
        self::assertEmailCount(1);

        $this->asksForALink('inconnue@exemple.fr');
        $unknown = [$this->client->getResponse()->getStatusCode(), $this->client->getResponse()->headers->get('Location')];
        self::assertEmailCount(1);

        self::assertSame($registered, $unknown);
        self::assertNull($this->users()->findOneByEmail(EmailAddress::fromString('inconnue@exemple.fr')));
    }

    #[TestDox('Suivre le lien connecte, crée le compte et mène à « Mes évènements »')]
    public function testFollowingTheLinkLogsInCreatesTheAccountAndLeadsToMyEvents(): void
    {
        self::assertNull($this->users()->findOneByEmail(EmailAddress::fromString('camille@exemple.fr')));

        $this->client->request('GET', $this->linkSentTo('camille@exemple.fr'));

        self::assertResponseRedirects('/evenements');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.organizer-bar', 'camille@exemple.fr');
        self::assertNotNull($this->users()->findOneByEmail(EmailAddress::fromString('camille@exemple.fr')));
    }

    #[TestDox('Un lien ne sert qu\'une fois')]
    public function testALinkServesOnlyOnce(): void
    {
        $link = $this->linkSentTo('camille@exemple.fr');
        $this->client->request('GET', $link);
        $this->client->request('GET', '/deconnexion');

        $this->client->request('GET', $link);

        self::assertResponseRedirects('/connexion');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.field__error', 'a expiré ou a déjà servi');
    }

    #[TestDox('Un lien dont on retouche l\'échéance se refuse')]
    public function testALinkWhoseExpiryIsTamperedWithIsRefused(): void
    {
        $link = $this->linkSentTo('camille@exemple.fr');
        \parse_str((string) \parse_url($link, \PHP_URL_QUERY), $query);
        $query['expires'] = (string) (\time() - 1);

        $this->client->request('GET', '/connexion/verifier?'.\http_build_query($query));

        self::assertResponseRedirects('/connexion');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.field__error', 'a expiré ou a déjà servi');
        self::assertNull($this->users()->findOneByEmail(EmailAddress::fromString('camille@exemple.fr')));
    }

    #[TestDox('Sans compte connecté, « Mes évènements » renvoie à la connexion')]
    public function testWithoutAnAccountMyEventsLeadsBackToTheLogin(): void
    {
        $this->client->request('GET', '/evenements');

        self::assertResponseRedirects('/connexion');
    }

    #[TestDox('Une adresse illisible se refuse sans rien envoyer')]
    public function testAnUnreadableAddressIsRefusedWithoutSendingAnything(): void
    {
        $this->asksForALink('camille.exemple.fr');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'ne semble pas valide');
        self::assertEmailCount(0);
    }

    #[TestDox('La sixième demande du quart d\'heure ne part pas')]
    public function testTheSixthRequestOfTheQuarterHourIsNotSent(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            $this->asksForALink('camille@exemple.fr');
            self::assertResponseRedirects('/connexion/envoye');
        }

        $this->asksForALink('camille@exemple.fr');

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        self::assertEmailCount(0);
    }

    /** Demande un lien et rend l'URL que l'e-mail porte. */
    private function linkSentTo(string $address): string
    {
        $this->asksForALink($address);
        $email = self::getMailerMessage();
        \assert($email instanceof Email);

        return $this->linkIn($email);
    }

    private function linkIn(Email $email): string
    {
        \preg_match('#href="([^"]+/connexion/verifier[^"]+)"#', (string) $email->getHtmlBody(), $match);

        return \html_entity_decode($match[1] ?? '');
    }

    private function users(): UserRepository
    {
        return self::getContainer()->get(UserRepository::class);
    }

    private function asksForALink(string $address): void
    {
        $this->client->request('GET', '/connexion');
        $this->client->submitForm('Recevoir mon lien de connexion', ['email' => $address]);
    }
}
