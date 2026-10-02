<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Core\Domain\EmailAddress;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\User;
use App\Tests\Support\Avatars;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mime\Email;

/**
 * « Garder mon historique » (#194, ADR-046) : une adresse, un lien par
 * e-mail, et la partie rattachée à un compte.
 */
final class KeepHistoryTest extends WebTestCase
{
    private KernelBrowser $client;

    private string $code;

    /** Le lien du dernier e-mail parti, relevé avant de suivre la redirection. */
    private ?string $link = null;

    private int $sent = 0;

    /** Le corps HTML du dernier e-mail parti. */
    private ?string $html = null;

    protected function setUp(): void
    {
        $this->client = self::createClient();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->code = self::getContainer()->get(OlympiadeFixtures::class)->load()->getJoinCode()->value;

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();
        self::getContainer()->get('limiter.historique')->create('bob@example.org')->reset();

        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', ['nickname' => 'Bob', 'avatar' => Avatars::next(), 'role' => 'player']);
        $this->client->followRedirect();
    }

    #[TestDox('« Moi » mène à « Garder mon historique », et l\'adresse donnée reçoit un lien')]
    public function testTheAddressReceivesALink(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/me');
        self::assertSelectorTextContains('a[href$="#settings-history"]', 'Garder mon historique');

        $this->asks('bob@example.org');

        self::assertSame(1, $this->sent);
        self::assertSelectorTextContains('#settings-history', 'Un lien est parti à bob@example.org');
        self::assertNull($this->participant()->getAccount());
    }

    #[TestDox("L'e-mail prend le gabarit des autres : « Garde ta partie », un bouton et le lien en clair")]
    public function testTheEmailTakesTheCommonLayout(): void
    {
        $this->asks('bob@example.org');

        $html = new Crawler((string) $this->html);
        $link = $this->linkInTheEmail();

        self::assertSame('Garde ta partie', $html->filter('title')->text());
        self::assertStringContainsString('Salut Bob', $html->text());
        self::assertSame($link, $html->selectLink('Garder mon historique')->attr('href'));
        self::assertSame($link, $html->selectLink($link)->attr('href'));
    }

    #[TestDox('Le lien confirmé rattache la partie au compte de cette adresse')]
    public function testTheConfirmedLinkKeepsTheGame(): void
    {
        $this->asks('bob@example.org');
        $link = $this->linkInTheEmail();

        // Ouvrir le lien ne rattache rien : un client de messagerie qui le
        // précharge ne doit pas décider à la place du joueur.
        $this->client->request('GET', $link);
        self::assertResponseIsSuccessful();
        self::assertNull($this->participant()->getAccount());

        $this->client->submitForm('Garder mon historique');
        self::assertSelectorTextContains('#history-done', 'rattachée à bob@example.org');
        self::assertSame('bob@example.org', $this->participant()->getAccount()?->getEmail()->value);

        $this->client->request('GET', '/e/'.$this->code.'/settings');
        self::assertSelectorTextContains('#settings-history', 'Rattaché à b***@example.org');

        $this->client->request('GET', '/e/'.$this->code.'/me');
        self::assertSelectorNotExists('a[href$="#settings-history"]');
    }

    #[TestDox('Une adresse déjà connue reprend son compte, sans en créer un second')]
    public function testAKnownAddressKeepsItsAccount(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $existing = new User(EmailAddress::fromString('bob@example.org'));
        $entityManager->persist($existing);
        $entityManager->flush();

        $this->asks('bob@example.org');
        $this->client->request('GET', $this->linkInTheEmail());
        $this->client->submitForm('Garder mon historique');

        self::assertSame($existing->getId()->toRfc4122(), $this->participant()->getAccount()?->getId()->toRfc4122());
        self::assertCount(1, $entityManager->getRepository(User::class)->findAll());
    }

    #[TestDox('Un lien trafiqué ou expiré ne rattache rien')]
    public function testATamperedLinkKeepsNothing(): void
    {
        $this->asks('bob@example.org');
        $link = \str_replace('bob%40example.org', 'eve%40example.org', $this->linkInTheEmail());

        $this->client->request('GET', $link);
        self::assertResponseStatusCodeSame(403);
        self::assertSelectorTextContains('.card__title', 'Ce lien n\'est plus valable');
    }

    #[TestDox('Une adresse illisible est refusée')]
    public function testAnUnreadableAddressIsRefused(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/settings');
        $this->client->submitForm('Recevoir le lien', ['email' => 'pas-une-adresse']);
        $this->client->followRedirect();

        self::assertSelectorTextContains('#settings-history .slip__error', 'ne ressemble pas');
        self::assertNull($this->link);
    }

    private function asks(string $email): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/settings');
        $this->client->submitForm('Recevoir le lien', ['email' => $email]);
        self::assertResponseRedirects();

        // Le collecteur de mails ne regarde que la dernière requête : on
        // relève avant de suivre la redirection.
        $this->sent = \count(self::getMailerMessages());
        $message = self::getMailerMessage();

        if ($message instanceof Email) {
            self::assertSame(1, \preg_match('#https?://\S+/historique\?\S+#', (string) $message->getTextBody(), $match));
            $this->link = $match[0];
            $this->html = (string) $message->getHtmlBody();
        }

        $this->client->followRedirect();
    }

    private function linkInTheEmail(): string
    {
        self::assertNotNull($this->link, 'Aucun e-mail n\'est parti.');

        return $this->link;
    }

    private function participant(): Participant
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $participant = $entityManager->getRepository(Participant::class)->findOneBy(['nickname' => 'Bob']);
        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }
}
