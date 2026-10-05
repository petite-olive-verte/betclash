<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Security\SessionCookie;
use App\Tests\Support\Avatars;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Le « nouveau lien » que le commissaire donne à un joueur qui a perdu sa
 * session (MVP-19). Le MVP a coupé le code de reprise à quatre chiffres :
 * c'est ce QR qui le remplace (doc/13-tickets.md §1).
 *
 * Ce qui compte n'est pas la forme de l'URL, c'est ce qu'elle permet et ce
 * qu'elle interdit : elle rouvre une session sur le bon participant, elle ne
 * sert qu'une fois, et elle ne pose rien sans qu'on ait confirmé.
 */
final class RecoveryLinkTest extends WebTestCase
{
    private const string PASSWORD = 'change-moi';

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

        foreach (LedgerGuard::install() as $sql) {
            $entityManager->getConnection()->executeStatement($sql);
        }

        $this->code = self::getContainer()->get(OlympiadeFixtures::class)->load()->getJoinCode()->value;

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();

        $this->joins('Tom');
        $this->client->getCookieJar()->clear();
        $this->joins('Olive');
        $this->takesTheDesk();
    }

    #[TestDox('Le desk affiche un QR de reprise, et pas un lien à cliquer')]
    public function testTheDeskShowsARecoveryQrAndNotALinkToClick(): void
    {
        $crawler = $this->asksALinkFor('Tom');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.recovery__qr svg');
        // Un lien cliquable inviterait le commissaire à ouvrir la reprise sur
        // son propre téléphone, et à y perdre le desk.
        self::assertCount(0, $crawler->filter('.recovery__qr a'));
    }

    #[TestDox('Le lien ouvre un écran de confirmation qui nomme le joueur')]
    public function testTheLinkOpensAConfirmationScreenThatNamesThePlayer(): void
    {
        $url = $this->recoveryUrlFor('Tom');

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $url);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Tom');
        // Rien n'a bougé tant qu'on n'a pas confirmé.
        self::assertNull($this->client->getCookieJar()->get(SessionCookie::NAME));
    }

    #[TestDox('Confirmer rouvre une session sur le bon participant')]
    public function testConfirmingReopensASessionOnTheRightParticipant(): void
    {
        $url = $this->recoveryUrlFor('Tom');

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $url);
        $this->client->submitForm('Reprendre ma place');
        $this->client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Tom');
        self::assertNotNull($this->client->getCookieJar()->get(SessionCookie::NAME));
    }

    #[TestDox('Le lien ne sert qu\'une fois')]
    public function testTheLinkOnlyServesOnce(): void
    {
        $url = $this->recoveryUrlFor('Tom');

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $url);
        $this->client->submitForm('Reprendre ma place');

        // Quelqu'un qui a photographié le QR par-dessus l'épaule arrive trop
        // tard : le lien est consommé.
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $url);

        self::assertResponseStatusCodeSame(Response::HTTP_GONE);
    }

    #[TestDox('Un nouveau lien invalide le précédent')]
    public function testANewLinkInvalidatesThePreviousOne(): void
    {
        $first = $this->recoveryUrlFor('Tom');
        $second = $this->recoveryUrlFor('Tom');

        self::assertNotSame($first, $second);

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $first);

        self::assertResponseStatusCodeSame(Response::HTTP_GONE);
    }

    #[TestDox('Un lien dont la signature ne tient pas est refusé')]
    public function testALinkWhoseSignatureDoesNotHoldIsRefused(): void
    {
        $url = $this->recoveryUrlFor('Tom');

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $url.'&role=staff');

        self::assertResponseStatusCodeSame(Response::HTTP_GONE);
    }

    #[TestDox('Reprendre sa place ferme les sessions restées ouvertes ailleurs')]
    public function testTakingBackYourPlaceClosesSessionsLeftOpenElsewhere(): void
    {
        // Le téléphone d'origine de Tom, toujours connecté quelque part.
        $url = $this->recoveryUrlFor('Tom');

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $url);
        $this->client->submitForm('Reprendre ma place');

        self::assertSame(1, $this->activeSessionsOf('Tom'));
    }

    #[TestDox('Un joueur sans le mot de passe ne donne de lien à personne')]
    public function testAPlayerWithoutThePasswordGivesALinkToNobody(): void
    {
        $this->client->getCookieJar()->clear();
        $this->joins('Curieuse');

        $this->client->request('POST', '/e/'.$this->code.'/desk/direction/link', [
            '_csrf_token' => 'au-hasard',
            'participant' => $this->participant('Tom')->getId()->toRfc4122(),
        ]);

        self::assertResponseRedirects('/e/'.$this->code.'/staff');
    }

    private function asksALinkFor(string $nickname): \Symfony\Component\DomCrawler\Crawler
    {
        $this->client->request('GET', '/e/'.$this->code.'/desk/direction');

        // Deux appuis depuis #147 : le desk dit d'abord que le lien révoquera
        // les sessions du joueur, et ne le produit qu'ensuite.
        $this->client->clickLink('Nouveau lien pour '.$nickname);
        $this->client->submitForm('Confirmer le nouveau lien');

        // L'écriture se termine par une redirection, et la page rend le QR une
        // fois : c'est la seule forme qu'un formulaire puisse prendre sous Turbo.
        return $this->client->followRedirect();
    }

    private function recoveryUrlFor(string $nickname): string
    {
        $link = $this->asksALinkFor($nickname)->filter('.recovery__qr')->attr('data-recovery-url') ?? '';

        self::assertNotSame('', $link);

        return $link;
    }

    private function activeSessionsOf(string $nickname): int
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        return \count($entityManager->getConnection()->fetchFirstColumn(
            'SELECT s.id FROM core_session s JOIN core_participant p ON p.id = s.participant_id WHERE p.nickname = ? AND s.revoked_at IS NULL',
            [$nickname],
        ));
    }

    private function participant(string $nickname): Participant
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        $participant = self::getContainer()->get(ParticipantRepository::class)->findOneBy(['nickname' => $nickname]);
        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }

    private function takesTheDesk(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/staff');
        $this->client->submitForm('Entrer comme commissaire', ['password' => self::PASSWORD]);
        $this->client->followRedirect();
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
    }
}
