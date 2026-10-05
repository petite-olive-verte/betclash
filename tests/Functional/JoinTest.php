<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Core\Domain\Avatar;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Session;
use App\Module\Core\Security\SessionCookie;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Entrer dans la partie de bout en bout : le QR, le formulaire, le cookie, et
 * les portes qu'il ouvre (doc/05-flow-invitation.md §3).
 */
final class JoinTest extends WebTestCase
{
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

        $this->code = self::getContainer()->get(OlympiadeFixtures::class)->load()->getJoinCode()->value;

        // Les essais comptés par adresse IP survivent au processus, et tous les
        // cas partagent 127.0.0.1 : on repart de zéro à chaque fois. Le limiteur
        // par appareil, lui, part d'un cookie neuf à chaque client.
        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();
    }

    #[TestDox("Le code mène au formulaire d'entrée")]
    public function testTheCodeLeadsToTheJoinForm(): void
    {
        $this->client->request('GET', '/j/'.$this->code);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="nickname"]');
        self::assertSelectorTextContains('h1', "Olympiade de l'adresse");
        self::assertCount(\count(Avatar::keys()), $this->client->getCrawler()->filter('input[name="avatar"]'));
    }

    #[TestDox('Le code se lit en minuscules et avec des tirets')]
    public function testTheCodeIsReadLowercaseAndWithDashes(): void
    {
        $this->client->request('GET', '/j/'.\strtolower(\substr($this->code, 0, 3)).'-'.\strtolower(\substr($this->code, 3)));

        self::assertResponseIsSuccessful();
    }

    #[TestDox("Un code inconnu n'apprend rien")]
    public function testAnUnknownCodeTeachesNothing(): void
    {
        $this->client->request('GET', '/j/ZZZZZZ');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSelectorTextContains('h1', 'Code inconnu');
    }

    #[TestDox('Un code mal formé dit la même chose')]
    public function testAMalformedCodeSaysTheSameThing(): void
    {
        $this->client->request('GET', '/j/abc');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSelectorTextContains('h1', 'Code inconnu');
    }

    #[TestDox('Entrer crée le participant, sa session et son cookie')]
    public function testJoiningCreatesTheParticipantItsSessionAndItsCookie(): void
    {
        $this->joins('Bob');

        self::assertResponseRedirects('/e/'.$this->code);

        $cookie = $this->client->getCookieJar()->get(SessionCookie::NAME);
        self::assertNotNull($cookie);

        $participant = $this->participant('Bob');
        self::assertSame('bob', $participant->getNicknameKey());
        self::assertSame(ParticipantRole::Player, $participant->getRole());
        self::assertSame('renard', $participant->getAvatar());

        $session = self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Session::class)
            ->findOneBy(['tokenHash' => SessionCookie::hash($cookie->getValue())]);

        self::assertInstanceOf(Session::class, $session);
        self::assertFalse($session->isStaff());
        self::assertSame($participant->getId()->toRfc4122(), $session->getParticipant()->getId()->toRfc4122());

        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.identity__nickname', 'Bob');
    }

    #[TestDox('« Je regarde » est un choix comme un autre')]
    public function testWatchingIsAChoiceLikeAnyOther(): void
    {
        $this->joins('Alice', role: 'spectator');

        self::assertSame(ParticipantRole::Spectator, $this->participant('Alice')->getRole());
    }

    #[TestDox('Un pseudo déjà pris est refusé, même écrit autrement')]
    public function testATakenNicknameIsRejectedEvenSpelledDifferently(): void
    {
        $this->joins('Bébé');
        $this->client->getCookieJar()->clear();

        $this->joins('BEBE', 'panda');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'déjà dans la partie');
        self::assertCount(1, self::getContainer()->get(EntityManagerInterface::class)->getRepository(Participant::class)->findAll());
    }

    #[TestDox('Un avatar déjà pris est grisé, et l\'entrée propose le premier libre')]
    public function testATakenAvatarIsGreyedOutAndTheFirstFreeOneIsOffered(): void
    {
        $this->joins('Alice', 'renard');
        $this->client->getCookieJar()->clear();

        $crawler = $this->client->request('GET', '/j/'.$this->code);

        self::assertNotNull($crawler->filter('#avatar-renard')->attr('disabled'));
        self::assertSelectorExists('label[for="avatar-renard"].avatars__choice--taken');
        self::assertNull($crawler->filter('#avatar-panda')->attr('disabled'));
        self::assertNotNull($crawler->filter('#avatar-panda')->attr('checked'));
        self::assertSelectorTextContains('.avatars__legend', 'déjà pris');
    }

    #[TestDox('Un avatar pris entre-temps est refusé : chacun le sien')]
    public function testAnAvatarTakenInTheMeantimeIsRefused(): void
    {
        // Bob a la page sous les yeux, le renard encore libre…
        $crawler = $this->client->request('GET', '/j/'.$this->code);
        $form = $crawler->selectButton('Entrer dans la partie')->form(['nickname' => 'Bob', 'avatar' => 'renard', 'role' => 'player']);
        $cookies = $this->client->getCookieJar()->all();

        // … Alice le prend avant lui…
        $this->client->getCookieJar()->clear();
        $this->joins('Alice', 'renard');
        $this->client->getCookieJar()->clear();

        foreach ($cookies as $cookie) {
            $this->client->getCookieJar()->set($cookie);
        }

        // … et l'envoi de Bob revient avec la grille à jour.
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field--rejected .field__error', 'Cet avatar est déjà pris');
        self::assertSame('Bob', $this->client->getCrawler()->filter('#nickname')->attr('value'));
        self::assertNotNull($this->client->getCrawler()->filter('#avatar-panda')->attr('checked'));
        self::assertCount(1, self::getContainer()->get(EntityManagerInterface::class)->getRepository(Participant::class)->findAll());
    }

    #[TestDox('Un pseudo trop court est refusé')]
    public function testATooShortNicknameIsRejected(): void
    {
        $this->joins('B');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorExists('.field__error');
    }

    #[TestDox("Sans cookie, l'écran joueur renvoie à l'entrée")]
    public function testWithoutACookieThePlayerScreenSendsBackToTheJoinForm(): void
    {
        $this->client->request('GET', '/e/'.$this->code);

        self::assertResponseRedirects('/j/'.$this->code);
    }

    #[TestDox("Une session révoquée n'authentifie plus")]
    public function testARevokedSessionNoLongerAuthenticates(): void
    {
        $this->joins('Bob');

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $session = $entityManager->getRepository(Session::class)->findAll()[0];
        $session->revoke();
        $entityManager->flush();

        $this->client->request('GET', '/e/'.$this->code);

        self::assertResponseRedirects('/j/'.$this->code);
    }

    #[TestDox("Quatre codes faux d'affilée ferment la porte")]
    public function testFourWrongCodesInARowCloseTheDoor(): void
    {
        foreach (['ZZZZZZ', 'YYYYYY', 'XXXXXX'] as $wrong) {
            $this->client->request('GET', '/j/'.$wrong);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        }

        $this->client->request('GET', '/j/WWWWWW');

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
    }

    #[TestDox("Une entrée réussie ne coûte pas d'essai")]
    public function testASuccessfulJoinCostsNoAttempt(): void
    {
        foreach (['Bob' => 'renard', 'Alice' => 'panda', 'Charlie' => 'hibou', 'Denise' => 'poulpe'] as $nickname => $avatar) {
            $this->joins($nickname, $avatar);
            self::assertResponseRedirects('/e/'.$this->code);
            $this->client->getCookieJar()->clear();
        }

        self::assertCount(4, self::getContainer()->get(EntityManagerInterface::class)->getRepository(Participant::class)->findAll());
    }

    #[TestDox('Le mot de passe du desk promeut la session')]
    public function testTheDeskPasswordPromotesTheSession(): void
    {
        $this->joins('Bob');

        $this->client->request('GET', '/e/'.$this->code.'/staff');
        self::assertResponseIsSuccessful();

        $this->client->submitForm('Entrer comme commissaire', ['password' => 'change-moi']);

        self::assertResponseRedirects('/e/'.$this->code);
        self::assertTrue(self::getContainer()->get(EntityManagerInterface::class)->getRepository(Session::class)->findAll()[0]->isStaff());

        $this->client->followRedirect();
        self::assertSelectorTextContains('.identity__role', 'Staff');
    }

    #[TestDox('Un mauvais mot de passe ne donne pas le desk')]
    public function testAWrongPasswordDoesNotGiveTheDesk(): void
    {
        $this->joins('Bob');

        $this->client->request('GET', '/e/'.$this->code.'/staff');
        $this->client->submitForm('Entrer comme commissaire', ['password' => 'au hasard']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertFalse(self::getContainer()->get(EntityManagerInterface::class)->getRepository(Session::class)->findAll()[0]->isStaff());
    }

    #[TestDox("L'écran du joueur et la page du mot de passe parlent de l'espace commissaire, jamais du « desk » (#247)")]
    public function testThePlayerScreensSayCommissionerNeverDesk(): void
    {
        $this->joins('Bob');

        $this->client->request('GET', '/e/'.$this->code);
        self::assertCount(1, $this->client->getCrawler()->selectLink('Je suis commissaire'));
        self::assertDoesNotMatchRegularExpression('/\\bdesk\\b/i', $this->client->getCrawler()->filter('main')->text());

        $this->client->clickLink('Je suis commissaire');
        self::assertSelectorTextSame('h1', 'L\'espace commissaire');
        self::assertDoesNotMatchRegularExpression('/\\bdesk\\b/i', $this->client->getCrawler()->filter('main')->text());

        $this->client->submitForm('Entrer comme commissaire', ['password' => 'change-moi']);
        $this->client->followRedirect();
        self::assertCount(1, $this->client->getCrawler()->selectLink('Ouvrir l\'espace commissaire'));
        self::assertDoesNotMatchRegularExpression('/\\bdesk\\b/i', $this->client->getCrawler()->filter('main')->text());
    }

    #[TestDox("Le desk n'est pas accessible sans session")]
    public function testTheDeskIsNotReachableWithoutASession(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/staff');

        self::assertResponseRedirects('/j/'.$this->code);
    }

    private function joins(string $nickname, string $avatar = 'renard', string $role = 'player'): void
    {
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'nickname' => $nickname,
            'avatar' => $avatar,
            'role' => $role,
        ]);
    }

    private function participant(string $nickname): Participant
    {
        $participant = self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Participant::class)
            ->findOneBy(['nickname' => $nickname]);

        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }
}
