<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Core\Domain\EmailAddress;
use App\Module\Core\Entity\StaffMember;
use App\Module\Core\Entity\User;
use App\Module\Core\Repository\SessionRepository;
use App\Module\Core\Security\SessionCookie;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Supprimer une partie (#253, ADR-051) : l'organisateur retire une partie
 * qu'il n'a pas lancée. Elle quitte sa liste, les téléphones et son code ;
 * rien n'est effacé en base.
 */
final class OrganizerDiscardTest extends WebTestCase
{
    use StartsTheGame;

    private KernelBrowser $client;

    private User $camille;

    private string $code;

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
        $event = self::getContainer()->get(OlympiadeFixtures::class)->load('pilat-a-velo', 'Le Pilat à vélo');
        $event->giveTo($this->camille);
        $entityManager->flush();
        $this->code = $event->getJoinCode()->value;

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();
        $this->client->loginUser($this->camille, 'organizer');
    }

    #[TestDox('Supprimer une partie ouverte la retire de « Mes évènements », et son code ne mène plus nulle part')]
    public function testDiscardingAnOpenGameRemovesItEverywhere(): void
    {
        $this->client->request('GET', '/evenements');
        $this->client->clickLink('Supprimer');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Le Pilat à vélo');

        $this->client->submitForm('Supprimer la partie', ['confirmation' => $this->code]);

        self::assertResponseRedirects('/evenements');
        $this->client->followRedirect();
        self::assertSelectorNotExists('.organizer-card');

        $this->client->request('GET', '/j/'.$this->code);
        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextContains('h1', 'Code inconnu');
    }

    #[TestDox('Un code mal retapé ne supprime rien')]
    public function testAMistypedCodeDiscardsNothing(): void
    {
        $this->client->request('GET', '/evenements/'.$this->code.'/supprimer');
        $this->client->submitForm('Supprimer la partie', ['confirmation' => 'ZZZZZZ']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[role="alert"]', 'Retape '.$this->code);

        $this->client->request('GET', '/evenements');
        self::assertCount(1, $this->client->getCrawler()->filter('.organizer-card'));
    }

    #[TestDox('Une partie lancée ne se supprime pas : pas de lien, et la route refuse même un envoi direct')]
    public function testALaunchedGameCannotBeDiscarded(): void
    {
        $this->joins('Alice', 'renard');
        $this->joins('Bob', 'panda');
        self::startTheGameOf($this->code);
        $this->client->loginUser($this->camille, 'organizer');

        $this->client->request('GET', '/evenements');
        self::assertCount(0, $this->client->getCrawler()->selectLink('Supprimer'));

        $this->client->request('POST', '/evenements/'.$this->code.'/supprimer', ['confirmation' => $this->code]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[role="alert"]', 'Une partie lancée ne se supprime pas');
        self::assertSelectorNotExists('input[name="confirmation"]');

        $this->client->request('GET', '/j/'.$this->code);
        self::assertResponseRedirects();
    }

    #[TestDox('Un membre invité de l\'équipe ne supprime pas la partie d\'un autre')]
    public function testAnInvitedMemberCannotDiscard(): void
    {
        $karim = new User(EmailAddress::fromString('karim@exemple.fr'));
        $this->entityManager()->persist($karim);
        $this->entityManager()->flush();
        $this->client->request('GET', '/evenements/'.$this->code.'/assistant/organisation');
        $this->client->submitForm('Inviter', ['invite[email]' => 'karim@exemple.fr']);
        $this->entityManager()->clear();
        $karim = $this->entityManager()->find(User::class, $karim->getId());
        self::assertInstanceOf(User::class, $karim);
        foreach ($this->entityManager()->getRepository(StaffMember::class)->findAll() as $member) {
            $member->accept($karim, new \DateTimeImmutable());
        }
        $this->entityManager()->flush();
        $this->client->loginUser($karim, 'organizer');

        $this->client->request('GET', '/evenements');
        self::assertCount(1, $this->client->getCrawler()->filter('.organizer-card'));
        self::assertCount(0, $this->client->getCrawler()->selectLink('Supprimer'));

        $this->client->request('GET', '/evenements/'.$this->code.'/supprimer');
        self::assertResponseStatusCodeSame(404);
    }

    #[TestDox('Les téléphones de la partie supprimée perdent leur session, et le livre de comptes garde ses lignes')]
    public function testThePhonesLoseTheirSessionAndTheLedgerKeepsItsLines(): void
    {
        $this->joins('Alice', 'renard');
        $token = $this->client->getCookieJar()->get(SessionCookie::NAME)?->getValue() ?? '';
        $ledger = $this->ledgerLines();
        self::assertGreaterThan(0, $ledger);
        $this->client->loginUser($this->camille, 'organizer');

        $this->client->request('GET', '/evenements/'.$this->code.'/supprimer');
        $this->client->submitForm('Supprimer la partie', ['confirmation' => \strtolower($this->code)]);
        self::assertResponseRedirects('/evenements');

        $this->entityManager()->clear();
        self::assertNull(self::getContainer()->get(SessionRepository::class)->findActiveByTokenHash(SessionCookie::hash($token)));
        self::assertSame($ledger, $this->ledgerLines());
    }

    #[TestDox('Un brouillon se supprime aussi')]
    public function testADraftCanBeDiscardedToo(): void
    {
        $this->client->request('GET', '/evenements/nouveau');
        $this->client->submitForm('Continuer', [
            'name' => 'Essai du mardi',
            'starts_at' => '2026-10-10T09:00',
            'ends_at' => '2026-10-11T18:00',
        ]);
        $this->client->request('GET', '/evenements');
        $card = $this->client->getCrawler()->filter('.organizer-card')->reduce(static fn ($c): bool => \str_contains($c->text(), 'Essai du mardi'));
        self::assertCount(1, $card);

        $this->client->click($card->selectLink('Supprimer')->link());
        // Le code de la partie est celui de l'adresse : /evenements/{code}/supprimer.
        $code = \explode('/', (string) \parse_url($this->client->getRequest()->getUri(), \PHP_URL_PATH))[2];
        $this->client->submitForm('Supprimer la partie', ['confirmation' => $code]);

        self::assertResponseRedirects('/evenements');
        $this->client->followRedirect();
        self::assertStringNotContainsString('Essai du mardi', $this->client->getCrawler()->filter('main')->text());
    }

    private function joins(string $nickname, string $avatar): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', ['nickname' => $nickname, 'avatar' => $avatar, 'role' => 'player']);
    }

    private function ledgerLines(): int
    {
        $lines = $this->entityManager()->getConnection()->fetchOne('SELECT count(*) FROM bet_ledger_entry');

        return \is_numeric($lines) ? (int) $lines : 0;
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
