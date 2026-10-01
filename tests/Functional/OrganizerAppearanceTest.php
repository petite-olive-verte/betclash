<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Module\Organizer\Domain\Appearance;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;

/**
 * Clair, sombre ou auto, sur les pages web de l'organisateur. Le choix vit
 * dans un cookie, et la page de connexion le porte déjà : il n'y a pas besoin
 * de compte pour le poser.
 */
final class OrganizerAppearanceTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    #[TestDox('Sans choix, la page de connexion reste en clair, et le dit')]
    public function testWithoutAChoiceTheLoginPageStaysLight(): void
    {
        $this->client->request('GET', '/connexion');

        self::assertSelectorExists('body[data-theme="light"]');
        self::assertSelectorTextContains('.organizer-appearance__choice[aria-pressed="true"]', 'Clair');
    }

    #[TestDox('Choisir « Sombre » ramène à la page, qui se rend en sombre')]
    public function testChoosingDarkLeadsBackToThePageRenderedDark(): void
    {
        $this->client->request('GET', '/connexion');
        $this->client->submitForm('Sombre');

        self::assertResponseRedirects('/connexion');
        $this->client->followRedirect();

        self::assertSelectorExists('body[data-theme="dark"]');
        self::assertSelectorTextContains('.organizer-appearance__choice[aria-pressed="true"]', 'Sombre');
    }

    #[TestDox("« Auto » laisse l'appareil décider : la page porte le script qui lit son réglage")]
    public function testAutoLetsTheDeviceDecide(): void
    {
        $this->client->request('GET', '/connexion');
        $this->client->submitForm('Auto');
        $crawler = $this->client->followRedirect();

        self::assertSelectorTextContains('.organizer-appearance__choice[aria-pressed="true"]', 'Auto');
        self::assertStringContainsString('prefers-color-scheme', $crawler->filter('body script')->text());
    }

    #[TestDox('Une valeur inconnue ne pose aucun cookie')]
    public function testAnUnknownValueSetsNoCookie(): void
    {
        $crawler = $this->client->request('GET', '/connexion');
        $token = $crawler->filter('.organizer-appearance input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/affichage', ['appearance' => 'rose', '_csrf_token' => $token, 'back' => '/connexion']);

        self::assertResponseRedirects('/connexion');
        self::assertNull($this->client->getCookieJar()->get(Appearance::COOKIE));
    }

    #[TestDox('Un retour vers un autre site est refusé : on revient à la connexion')]
    public function testAReturnToAnotherSiteIsRefused(): void
    {
        foreach (['//ailleurs.example', 'https://ailleurs.example', '/\\ailleurs.example'] as $elsewhere) {
            $this->client->request('POST', '/affichage', ['appearance' => 'dark', 'back' => $elsewhere]);

            self::assertResponseRedirects('/connexion');
        }
    }

    #[TestDox('Un cookie illisible retombe sur le mode de la maquette')]
    public function testAnUnreadableCookieFallsBackToTheDefault(): void
    {
        $this->client->getCookieJar()->set(new Cookie(Appearance::COOKIE, 'rose'));

        $this->client->request('GET', '/connexion');

        self::assertSelectorExists('body[data-theme="light"]');
    }
}
