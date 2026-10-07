<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Tests\Support\Avatars;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

/**
 * La sortie du desk (#125) : personne ne reste enfermé sur un écran de staff.
 *
 * La garantie que cette suite tient, exactement : les dix sections du desk
 * portent « Ma partie » dans leur en-tête (#257), sa porte — le mot de passe,
 * ses trois réponses comprises — porte « Revenir à la partie » ; ce retour ne
 * fait pas perdre le desk ; et l'écran de saisie d'un duel n'en porte pas, il
 * remonte à la liste qui le porte.
 *
 * Les sections sont énumérées en dur : la suite tient la liste qu'elle nomme,
 * pas les sections qu'on ajoutera après elle.
 */
final class DeskExitTest extends WebTestCase
{
    use StartsTheGame;

    private const string PASSWORD = 'change-moi';

    /** Les sections de l'espace commissaire, chacune avec son en-tête. */
    private const array SECTIONS = [
        '/desk',
        '/desk/direction',
        '/desk/scoring',
        '/desk/screen',
        '/desk/matches',
        '/desk/games',
        '/desk/teams',
        '/desk/disputes',
        '/desk/ceremony',
        '/desk/rankings',
    ];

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

        // Seul le limiteur de l'entrée par code se remet à zéro : il est clé par
        // IP, donc partagé par toute la suite. Celui du mot de passe du desk
        // est clé par participant, et chaque mise en place en crée de neufs.
        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();

        foreach (['Alice', 'Bob', 'Chloé'] as $nickname) {
            $this->joins($nickname);
            $this->client->getCookieJar()->clear();
        }

        // Le téléphone qui reste en main est celui du commissaire.
        $this->joins('Olive');
    }

    #[TestDox('Chaque section du desk ramène à la partie depuis son en-tête, en un appui')]
    public function testEverySectionOfTheDeskLeadsBackToTheGameFromItsHeader(): void
    {
        $this->takesTheDesk();

        foreach (self::SECTIONS as $section) {
            $crawler = $this->client->request('GET', '/e/'.$this->code.$section);

            self::assertResponseIsSuccessful($section);

            // L'en-tête, pas la feuille de « Plus » : le retour se voit sans
            // rien ouvrir, et il n'y en a qu'un.
            self::assertSame(
                ['Ma partie'],
                $crawler->filter('a[href="/e/'.$this->code.'"]')->each(static fn (Crawler $link): string => \trim($link->text(''))),
                $section.' ne ramène pas à la partie, ou plus d\'une fois',
            );
            self::assertCount(1, $crawler->filter('.desk-head a[href="/e/'.$this->code.'"]'), $section);
        }
    }

    #[TestDox('Revenir à la partie ne fait pas perdre le desk')]
    public function testGoingBackToTheGameDoesNotLoseTheDesk(): void
    {
        $this->takesTheDesk();

        $section = $this->client->request('GET', '/e/'.$this->code.'/desk');
        $this->client->click($section->filter('.desk-head a[href="/e/'.$this->code.'"]')->link());

        // Changer d'écran n'est pas changer de rôle : le téléphone est toujours
        // staff, et le desk se reprend d'un appui.
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.identity__role', 'Staff');
        self::assertSelectorExists('a[href="/e/'.$this->code.'/desk"]');
    }

    #[TestDox('La porte du desk laisse repartir sans donner le mot de passe')]
    public function testTheDeskDoorLetsYouLeaveWithoutGivingThePassword(): void
    {
        $crawler = $this->client->request('GET', '/e/'.$this->code.'/staff');

        self::assertResponseIsSuccessful();
        $this->assertLeadsBackToTheGame($crawler, 'la porte du desk');
    }

    #[TestDox('Un mot de passe refusé laisse repartir')]
    public function testARefusedPasswordStillLetsYouLeave(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/staff');
        $crawler = $this->client->submitForm('Entrer comme commissaire', ['password' => 'pas-le-bon']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertLeadsBackToTheGame($crawler, 'le mot de passe refusé');
    }

    #[TestDox('Les essais épuisés parlent du mot de passe, et laissent repartir')]
    public function testExhaustedAttemptsSpeakOfThePasswordAndLetYouLeave(): void
    {
        $crawler = new Crawler();

        // Cinq essais passent, le sixième est refusé par le limiteur.
        for ($attempt = 1; $attempt <= 6; ++$attempt) {
            $this->client->request('GET', '/e/'.$this->code.'/staff');
            $crawler = $this->client->submitForm('Entrer comme commissaire', ['password' => 'pas-le-bon']);
        }

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        self::assertSelectorTextContains('.card__text', 'mots de passe');
        self::assertSelectorTextNotContains('.card__text', 'code');
        self::assertSelectorTextNotContains('.card__text', 'QR');
        $this->assertLeadsBackToTheGame($crawler, 'les essais épuisés');
    }

    #[TestDox("L'écran de saisie d'un duel n'a pas de sortie : il remonte à la liste")]
    public function testTheDuelScoringScreenHasNoExitAndGoesBackToTheList(): void
    {
        self::startTheGameOf($this->code);
        $this->takesTheDesk();
        $this->publishes();

        $list = $this->client->request('GET', '/e/'.$this->code.'/desk/scoring');
        $crawler = $this->client->click($list->filter('.row--tap')->first()->link());

        self::assertResponseIsSuccessful();

        // Rien de neuf à côté des deux boutons de manche : l'écran remonte à la
        // liste, et c'est la liste qui porte la sortie.
        self::assertCount(0, $crawler->filter('a[href="/e/'.$this->code.'"]'));
        self::assertSame('‹ Duels à saisir', \trim($crawler->filter('.market__back')->text('')));
    }

    private function assertLeadsBackToTheGame(Crawler $crawler, string $where): void
    {
        self::assertSame(
            'Revenir à la partie',
            \trim($crawler->filter('a[href="/e/'.$this->code.'"]')->text('')),
            $where.' ne ramène pas à la partie',
        );
    }

    private function publishes(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/desk');
        $this->client->submitForm('Générer le tour 1');
        $this->client->followRedirect();
        $this->client->submitForm('Publier le tour 1');
        $this->client->followRedirect();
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
