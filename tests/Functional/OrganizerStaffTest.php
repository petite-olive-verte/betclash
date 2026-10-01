<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Core\Domain\EmailAddress;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\User;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\SessionRepository;
use App\Module\Core\Security\SessionCookie;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email;

/**
 * L'équipe d'organisation (#174) : l'organisateur invite par e-mail, le lien
 * connecte l'invité et accepte l'invitation, et le desk s'ouvre à un membre
 * sans le mot de passe de `.env`.
 */
final class OrganizerStaffTest extends WebTestCase
{
    private KernelBrowser $client;

    private User $camille;

    private Event $event;

    protected function setUp(): void
    {
        $this->client = self::createClient();

        $entityManager = $this->entityManager();
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->camille = $this->account('camille@exemple.fr');
        $this->event = self::getContainer()->get(OlympiadeFixtures::class)->load('olympiade-camille', 'Olympiade de Camille');
        $this->event->giveTo($this->camille);
        $entityManager->flush();

        self::getContainer()->get('limiter.organizer_login_link')->create('karim@exemple.fr')->reset();
        self::getContainer()->get('limiter.organizer_login_link_ip')->create('127.0.0.1')->reset();
        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();

        $this->client->loginUser($this->camille, 'organizer');
    }

    #[TestDox("Inviter envoie à l'adresse un e-mail qui porte son lien, et la ligne attend")]
    public function testInvitingSendsTheAddressAnEmailWithItsLinkAndTheRowWaits(): void
    {
        $this->invites('Karim@Exemple.fr', 'scorekeeper');

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        \assert($email instanceof Email);
        self::assertEmailAddressContains($email, 'To', 'karim@exemple.fr');
        self::assertStringContainsString('Olympiade de Camille', (string) $email->getSubject());
        self::assertStringContainsString('/connexion/verifier?', (string) $email->getHtmlBody());

        $this->client->followRedirect();
        $row = $this->client->getCrawler()->filter('.organizer-member')->last();
        self::assertStringContainsString('karim@exemple.fr', $row->text());
        self::assertStringContainsString('En attente', $row->text());
    }

    #[TestDox("L'invitation reprend la maquette : qui invite, « Tu es greffier », ses trois gestes, « Accepter » et le lien en clair")]
    public function testTheInvitationEmailFollowsTheMockup(): void
    {
        $this->invites('karim@exemple.fr', 'scorekeeper');

        $email = self::getMailerMessage();
        \assert($email instanceof Email);
        self::assertSame('camille@exemple.fr te propose d\'être greffier de « Olympiade de Camille »', $email->getSubject());
        $link = $this->linkIn($email);
        $html = new Crawler((string) $email->getHtmlBody());

        self::assertSame('Tu es greffier', $html->filter('title')->text());
        self::assertStringContainsString('Olympiade de Camille', $html->text());
        self::assertStringContainsString('camille@exemple.fr t\'a ajouté à l\'organisation', $html->text());
        self::assertStringContainsString('Un tap par manche gagnée.', $html->text());
        self::assertSame($link, $html->selectLink('Accepter')->attr('href'));
        self::assertSame($link, $html->selectLink($link)->attr('href'));
        self::assertStringContainsString($link, (string) $email->getTextBody());
    }

    #[TestDox("Le commissaire reçoit la variante de la maquette : « Tu es commissaire », et ce qu'il pilote")]
    public function testTheCommissionerGetsHisOwnInvitation(): void
    {
        $this->invites('karim@exemple.fr', 'commissioner');

        $email = self::getMailerMessage();
        \assert($email instanceof Email);
        self::assertStringContainsString('te propose d\'être commissaire', (string) $email->getSubject());
        $html = new Crawler((string) $email->getHtmlBody());

        self::assertSame('Tu es commissaire', $html->filter('title')->text());
        self::assertStringContainsString('Tu tranches les litiges', $html->text());
        self::assertStringNotContainsString('Un tap par manche gagnée.', $html->text());
    }

    #[TestDox("Suivre le lien de l'invitation connecte, l'accepte, et la partie apparaît chez l'invité")]
    public function testFollowingTheInvitationLinkLogsInAcceptsItAndTheGameShowsUp(): void
    {
        $this->invites('karim@exemple.fr', 'commissioner');
        $link = $this->linkIn(self::getMailerMessage());

        $this->client->request('GET', '/deconnexion');
        $this->client->request('GET', $link);
        $this->client->followRedirect();

        $card = $this->client->getCrawler()->filter('.organizer-card');
        self::assertCount(1, $card);
        self::assertStringContainsString('Olympiade de Camille', $card->text());
        self::assertStringContainsString('Commissaire', $card->text());

        $this->client->request('GET', '/evenements/'.$this->code());
        self::assertResponseIsSuccessful();
    }

    #[TestDox("L'organisateur prend le desk depuis le téléphone qui a rejoint la partie, sans mot de passe")]
    public function testTheOrganizerTakesTheDeskFromTheJoinedPhoneWithoutPassword(): void
    {
        $this->joins('Camille');

        $this->takesTheDesk();

        self::assertResponseRedirects('/e/'.$this->code().'/desk');
        self::assertTrue($this->phoneSession()->isStaff());
    }

    #[TestDox("Le pont ne promeut rien sur un simple GET : c'est un geste qui engage")]
    public function testTheBridgePromotesNothingOnAPlainGet(): void
    {
        $this->joins('Camille');

        $this->client->request('GET', '/evenements/'.$this->code().'/desk');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form button[type="submit"]');
        self::assertFalse($this->phoneSession()->isStaff());
    }

    #[TestDox('Un membre invité qui a accepté prend le desk ; retiré, il le perd')]
    public function testAnAcceptedMemberTakesTheDeskAndLosesItOnceRevoked(): void
    {
        $this->invites('karim@exemple.fr', 'scorekeeper');
        $link = $this->linkIn(self::getMailerMessage());
        $this->client->request('GET', '/deconnexion');
        $this->client->request('GET', $link);
        $this->joins('Karim');

        $this->takesTheDesk();
        self::assertTrue($this->phoneSession()->isStaff());

        $this->client->loginUser($this->camille, 'organizer');
        $this->client->request('GET', '/evenements/'.$this->code().'/assistant/organisation');
        $this->client->submitForm('Retirer karim@exemple.fr');

        self::assertFalse($this->phoneSession()->isStaff());
    }

    #[TestDox('Une partie sans propriétaire garde la porte du mot de passe')]
    public function testAGameWithoutOwnerKeepsThePasswordDoor(): void
    {
        $orphan = self::getContainer()->get(OlympiadeFixtures::class)->load('olympiade-orpheline', 'Olympiade orpheline');
        $code = $orphan->getJoinCode()->value;
        $this->client->request('GET', '/j/'.$code);
        $this->client->submitForm('Entrer dans la partie', ['nickname' => 'Alice', 'avatar' => 'hibou', 'role' => 'player']);

        $this->client->request('GET', '/e/'.$code.'/staff');
        $this->client->submitForm('Prendre le desk', ['password' => 'change-moi']);

        self::assertResponseRedirects('/e/'.$code);
        self::assertTrue($this->phoneSession()->isStaff());
    }

    #[TestDox("Un téléphone qui n'a pas rejoint la partie est invité à la rejoindre d'abord")]
    public function testAPhoneThatHasNotJoinedIsAskedToJoinFirst(): void
    {
        $this->client->request('GET', '/evenements/'.$this->code().'/desk');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="/j/'.$this->code().'"]');
    }

    #[TestDox('Un compte étranger à la partie ne prend pas le desk')]
    public function testAnAccountForeignToTheGameDoesNotTakeTheDesk(): void
    {
        $this->joins('Bob');
        $this->client->loginUser($this->account('bob@exemple.fr'), 'organizer');

        $this->client->request('POST', '/evenements/'.$this->code().'/desk');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertFalse($this->phoneSession()->isStaff());
    }

    #[TestDox("Une invitation retirée n'ouvre plus rien")]
    public function testARevokedInvitationOpensNothingAnymore(): void
    {
        $this->invites('karim@exemple.fr', 'scorekeeper');
        $link = $this->linkIn(self::getMailerMessage());
        $this->client->followRedirect();
        $this->client->submitForm('Retirer karim@exemple.fr');

        $this->client->request('GET', '/deconnexion');
        $this->client->request('GET', $link);
        $this->client->followRedirect();

        self::assertCount(0, $this->client->getCrawler()->filter('.organizer-card'));
        $this->client->request('GET', '/evenements/'.$this->code());
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    #[TestDox('Le rôle d\'un membre se change')]
    public function testAMembersRoleChanges(): void
    {
        $this->invites('karim@exemple.fr', 'scorekeeper');
        $this->client->followRedirect();

        $select = (string) $this->client->getCrawler()->filter('select[name^="members["]')->attr('name');
        $this->client->submitForm('Enregistrer', [$select => 'commissioner']);
        $this->client->followRedirect();

        self::assertSelectorExists('select[name="'.$select.'"] option[value="commissioner"][selected]');
    }

    private function takesTheDesk(): void
    {
        $this->client->request('GET', '/evenements/'.$this->code().'/desk');
        $this->client->submitForm('Prendre le desk');
    }

    private function invites(string $address, string $role): void
    {
        $this->client->request('GET', '/evenements/'.$this->code().'/assistant/organisation');
        $this->client->submitForm('Inviter', ['invite[email]' => $address, 'invite[role]' => $role]);
    }

    private function joins(string $nickname): void
    {
        $this->client->request('GET', '/j/'.$this->code());
        $this->client->submitForm('Entrer dans la partie', ['nickname' => $nickname, 'avatar' => 'hibou', 'role' => 'player']);
    }

    private function phoneSession(): \App\Module\Core\Entity\Session
    {
        $this->entityManager()->clear();
        $token = $this->client->getCookieJar()->get(SessionCookie::NAME)?->getValue() ?? '';
        $session = self::getContainer()->get(SessionRepository::class)->findActiveByTokenHash(SessionCookie::hash($token));
        self::assertNotNull($session);

        return $session;
    }

    private function linkIn(mixed $email): string
    {
        \assert($email instanceof Email);
        \preg_match('#href="([^"]+/connexion/verifier[^"]+)"#', (string) $email->getHtmlBody(), $match);

        return \html_entity_decode($match[1] ?? '');
    }

    private function code(): string
    {
        $event = self::getContainer()->get(EventRepository::class)->find($this->event->getId());
        self::assertInstanceOf(Event::class, $event);

        return $event->getJoinCode()->value;
    }

    private function account(string $address): User
    {
        $user = new User(EmailAddress::fromString($address));
        $this->entityManager()->persist($user);
        $this->entityManager()->flush();

        return $user;
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
