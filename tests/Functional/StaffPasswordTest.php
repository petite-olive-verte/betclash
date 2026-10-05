<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Core\Domain\EmailAddress;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Session;
use App\Module\Core\Entity\User;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\SessionRepository;
use App\Module\Core\Security\SessionCookie;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Le mot de passe commissaire se règle dans la partie (#246) : l'organisateur
 * le choisit à l'étape « L'organisation », et « Entrer comme commissaire » le compare à
 * celui de la partie avant celui du serveur.
 */
final class StaffPasswordTest extends WebTestCase
{
    use StartsTheGame;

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

        $this->camille = new User(EmailAddress::fromString('camille@exemple.fr'));
        $entityManager->persist($this->camille);
        $this->event = self::getContainer()->get(OlympiadeFixtures::class)->load('olympiade-camille', 'Olympiade de Camille');
        $this->event->giveTo($this->camille);
        $entityManager->flush();

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();

        $this->client->loginUser($this->camille, 'organizer');
    }

    #[TestDox("Le mot de passe choisi par l'organisateur ouvre le desk de sa partie")]
    public function testThePasswordChosenByTheOrganizerOpensTheDesk(): void
    {
        $this->setsThePassword('tournoi-du-lac');
        $this->joins('Alice');

        $this->typesThePassword('tournoi-du-lac');

        self::assertResponseRedirects('/e/'.$this->code());
        self::assertTrue($this->phoneSession()->isStaff());
    }

    #[TestDox("Une partie qui a son mot de passe n'ouvre plus le desk avec celui du serveur")]
    public function testAGameWithItsOwnPasswordRefusesTheServerOne(): void
    {
        $this->setsThePassword('tournoi-du-lac');
        $this->joins('Alice');

        $this->typesThePassword('change-moi');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'bon mot de passe');
        self::assertFalse($this->phoneSession()->isStaff());
    }

    #[TestDox('Un mot de passe de moins de 8 caractères est refusé, et la partie garde le sien')]
    public function testAPasswordShorterThanEightCharactersIsRefused(): void
    {
        $this->setsThePassword('lac');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.organizer-error', '8 caractères');

        $this->joins('Alice');
        $this->typesThePassword('change-moi');
        self::assertTrue($this->phoneSession()->isStaff());
    }

    #[TestDox('Changer le mot de passe retire le desk aux téléphones entrés avec')]
    public function testChangingThePasswordTakesTheDeskBackFromPhonesThatUsedIt(): void
    {
        $this->setsThePassword('tournoi-du-lac');
        $this->joins('Alice');
        $this->typesThePassword('tournoi-du-lac');
        self::assertTrue($this->phoneSession()->isStaff());

        $this->setsThePassword('nouveau-mot-de-passe');

        self::assertFalse($this->phoneSession()->isStaff());
    }

    #[TestDox("Changer le mot de passe laisse le desk au téléphone de l'organisateur, entré par le pont")]
    public function testChangingThePasswordLeavesTheDeskToThePhoneThatCameThroughTheBridge(): void
    {
        $this->joins('Camille');
        $this->client->request('GET', '/evenements/'.$this->code().'/desk');
        $this->client->submitForm('Ouvrir l\'espace commissaire sur ce téléphone');
        self::assertTrue($this->phoneSession()->isStaff());

        $this->setsThePassword('nouveau-mot-de-passe');

        self::assertTrue($this->phoneSession()->isStaff());
    }

    #[TestDox('Après 20 mauvais mots de passe depuis la même adresse, même en changeant de pseudo, le formulaire se ferme un quart d\'heure')]
    public function testTwentyWrongPasswordsFromOneAddressCloseTheForm(): void
    {
        // Le compteur vit le temps d'un noyau en test : il faut le garder
        // d'une requête à l'autre.
        $this->client->disableReboot();
        $this->setsThePassword('tournoi-du-lac');

        foreach (['Alice' => 'renard', 'Bob' => 'panda', 'Chloé' => 'poulpe', 'David' => 'lion'] as $nickname => $avatar) {
            $this->client->getCookieJar()->clear();
            $this->joins($nickname, $avatar);

            for ($attempt = 0; $attempt < 5; ++$attempt) {
                $this->typesThePassword('mauvais-mot');
                self::assertResponseStatusCodeSame(422);
            }
        }

        $this->client->getCookieJar()->clear();
        $this->joins('Emma', 'abeille');
        $this->typesThePassword('tournoi-du-lac');

        self::assertResponseStatusCodeSame(429);
        self::assertFalse($this->phoneSession()->isStaff());
    }

    #[TestDox("L'organisateur relit le mot de passe de sa partie à l'étape « L'organisation »")]
    public function testTheOrganizerReadsThePasswordBack(): void
    {
        $this->setsThePassword('tournoi-du-lac');

        $this->client->request('GET', '/evenements/'.$this->code().'/assistant/organisation');

        self::assertInputValueSame('staff_password', 'tournoi-du-lac');
    }

    #[TestDox("L'organisateur change le mot de passe d'une partie déjà lancée")]
    public function testTheOrganizerChangesThePasswordOfARunningGame(): void
    {
        $this->joins('Bob', 'renard');
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($this->camille, 'organizer');
        $this->joins('Alice');
        self::startTheGameOf($this->code());

        $this->setsThePassword('tournoi-du-lac');
        $this->typesThePassword('tournoi-du-lac');

        self::assertTrue($this->phoneSession()->isStaff());
    }

    #[TestDox("Un membre invité de l'équipe ne règle pas le mot de passe : l'assistant ne lui répond pas")]
    public function testAnInvitedMemberCannotSetThePassword(): void
    {
        $karim = new User(EmailAddress::fromString('karim@exemple.fr'));
        $this->entityManager()->persist($karim);
        $this->entityManager()->flush();
        $this->client->request('GET', '/evenements/'.$this->code().'/assistant/organisation');
        $this->client->submitForm('Inviter', ['invite[email]' => 'karim@exemple.fr']);
        $this->client->loginUser($karim, 'organizer');
        $this->client->request('GET', '/evenements');

        $this->client->request('POST', '/evenements/'.$this->code().'/assistant/organisation', ['action' => 'staff:password', 'staff_password' => 'pris-par-karim']);

        self::assertResponseStatusCodeSame(404);
        $this->joins('Alice');
        $this->typesThePassword('pris-par-karim');
        self::assertFalse($this->phoneSession()->isStaff());
    }

    #[TestDox('Un bon mot de passe ne compte pas parmi les 20 échecs')]
    public function testARightPasswordDoesNotCountAmongTheFailures(): void
    {
        $this->client->disableReboot();
        $this->setsThePassword('tournoi-du-lac');

        foreach (['Alice' => 'renard', 'Bob' => 'panda', 'Chloé' => 'poulpe', 'David' => 'lion'] as $nickname => $avatar) {
            $this->client->getCookieJar()->clear();
            $this->joins($nickname, $avatar);

            for ($attempt = 0; $attempt < ('David' === $nickname ? 4 : 5); ++$attempt) {
                $this->typesThePassword('mauvais-mot');
            }
        }

        $this->client->getCookieJar()->clear();
        $this->joins('Emma', 'abeille');
        $this->typesThePassword('tournoi-du-lac');
        self::assertResponseRedirects();

        $this->typesThePassword('mauvais-mot');
        self::assertResponseStatusCodeSame(422);
    }

    private function setsThePassword(string $password): void
    {
        $this->client->request('GET', '/evenements/'.$this->code().'/assistant/organisation');
        $this->client->submitForm('Enregistrer le mot de passe', ['staff_password' => $password]);
    }

    private function typesThePassword(string $password): void
    {
        $this->client->request('GET', '/e/'.$this->code().'/staff');
        $this->client->submitForm('Entrer comme commissaire', ['password' => $password]);
    }

    private function joins(string $nickname, string $avatar = 'hibou'): void
    {
        $this->client->request('GET', '/j/'.$this->code());
        $this->client->submitForm('Entrer dans la partie', ['nickname' => $nickname, 'avatar' => $avatar, 'role' => 'player']);
    }

    private function phoneSession(): Session
    {
        $this->entityManager()->clear();
        $token = $this->client->getCookieJar()->get(SessionCookie::NAME)?->getValue() ?? '';
        $session = self::getContainer()->get(SessionRepository::class)->findActiveByTokenHash(SessionCookie::hash($token));
        self::assertNotNull($session);

        return $session;
    }

    private function code(): string
    {
        $event = self::getContainer()->get(EventRepository::class)->find($this->event->getId());
        self::assertInstanceOf(Event::class, $event);

        return $event->getJoinCode()->value;
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
