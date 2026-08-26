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
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Entrer dans la partie de bout en bout : le QR, le formulaire, le cookie, et
 * les portes qu'il ouvre (doc/05-flow-invitation.md §3).
 */
final class RejoindreTest extends WebTestCase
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

    public function testLeCodeMeneAuFormulaireDEntree(): void
    {
        $this->client->request('GET', '/j/'.$this->code);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="pseudo"]');
        self::assertSelectorTextContains('h1', "Olympiade de l'adresse");
        self::assertCount(\count(Avatar::keys()), $this->client->getCrawler()->filter('input[name="avatar"]'));
    }

    public function testLeCodeSeLitEnMinusculesEtAvecDesTirets(): void
    {
        $this->client->request('GET', '/j/'.\strtolower(\substr($this->code, 0, 3)).'-'.\strtolower(\substr($this->code, 3)));

        self::assertResponseIsSuccessful();
    }

    public function testUnCodeInconnuNApprendRien(): void
    {
        $this->client->request('GET', '/j/ZZZZZZ');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSelectorTextContains('h1', 'Code inconnu');
    }

    public function testUnCodeMalFormeDitLaMemeChose(): void
    {
        $this->client->request('GET', '/j/abc');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSelectorTextContains('h1', 'Code inconnu');
    }

    public function testEntrerCreeLeParticipantSaSessionEtSonCookie(): void
    {
        $this->rejoint('Bob');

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
        self::assertSelectorTextContains('.identite__pseudo', 'Bob');
    }

    public function testJeRegardeEstUnChoixCommeUnAutre(): void
    {
        $this->rejoint('Alice', role: 'spectator');

        self::assertSame(ParticipantRole::Spectator, $this->participant('Alice')->getRole());
    }

    public function testUnPseudoDejaPrisEstRefuseMemeEcritAutrement(): void
    {
        $this->rejoint('Bébé');
        $this->client->getCookieJar()->clear();

        $this->rejoint('BEBE');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.champ__erreur', 'déjà dans la partie');
        self::assertCount(1, self::getContainer()->get(EntityManagerInterface::class)->getRepository(Participant::class)->findAll());
    }

    public function testUnPseudoTropCourtEstRefuse(): void
    {
        $this->rejoint('B');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorExists('.champ__erreur');
    }

    public function testSansCookieLEcranJoueurRenvoieALEntree(): void
    {
        $this->client->request('GET', '/e/'.$this->code);

        self::assertResponseRedirects('/j/'.$this->code);
    }

    public function testUneSessionRevoqueeNAuthentifiePlus(): void
    {
        $this->rejoint('Bob');

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $session = $entityManager->getRepository(Session::class)->findAll()[0];
        $session->revoke();
        $entityManager->flush();

        $this->client->request('GET', '/e/'.$this->code);

        self::assertResponseRedirects('/j/'.$this->code);
    }

    public function testQuatreCodesFauxDAffileeFermentLaPorte(): void
    {
        foreach (['ZZZZZZ', 'YYYYYY', 'XXXXXX'] as $faux) {
            $this->client->request('GET', '/j/'.$faux);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        }

        $this->client->request('GET', '/j/WWWWWW');

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
    }

    public function testUneEntreeReussieNeCoutePasDEssai(): void
    {
        foreach (['Bob', 'Alice', 'Charlie', 'Denise'] as $pseudo) {
            $this->rejoint($pseudo);
            self::assertResponseRedirects('/e/'.$this->code);
            $this->client->getCookieJar()->clear();
        }

        self::assertCount(4, self::getContainer()->get(EntityManagerInterface::class)->getRepository(Participant::class)->findAll());
    }

    public function testLeMotDePasseDuDeskPromeutLaSession(): void
    {
        $this->rejoint('Bob');

        $this->client->request('GET', '/e/'.$this->code.'/staff');
        self::assertResponseIsSuccessful();

        $this->client->submitForm('Prendre le desk', ['mot_de_passe' => 'change-moi']);

        self::assertResponseRedirects('/e/'.$this->code);
        self::assertTrue(self::getContainer()->get(EntityManagerInterface::class)->getRepository(Session::class)->findAll()[0]->isStaff());

        $this->client->followRedirect();
        self::assertSelectorTextContains('.identite__role', 'Staff');
    }

    public function testUnMauvaisMotDePasseNeDonnePasLeDesk(): void
    {
        $this->rejoint('Bob');

        $this->client->request('GET', '/e/'.$this->code.'/staff');
        $this->client->submitForm('Prendre le desk', ['mot_de_passe' => 'au hasard']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertFalse(self::getContainer()->get(EntityManagerInterface::class)->getRepository(Session::class)->findAll()[0]->isStaff());
    }

    public function testLeDeskNEstPasAccessibleSansSession(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/staff');

        self::assertResponseRedirects('/j/'.$this->code);
    }

    private function rejoint(string $pseudo, string $avatar = 'renard', string $role = 'player'): void
    {
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'pseudo' => $pseudo,
            'avatar' => $avatar,
            'role' => $role,
        ]);
    }

    private function participant(string $pseudo): Participant
    {
        $participant = self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Participant::class)
            ->findOneBy(['nickname' => $pseudo]);

        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }
}
