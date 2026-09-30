<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Le socle posé par MVP-01 doit rester debout : la page d'accueil répond, et
 * elle sert bien l'importmap (donc Turbo et Stimulus) attendue par AssetMapper.
 */
final class HomeControllerTest extends WebTestCase
{
    #[TestDox("La page d'accueil répond et sert l'importmap")]
    public function testHomePageRespondsAndServesTheImportmap(): void
    {
        $client = self::createClient();
        $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('script[type="importmap"]');
    }

    #[TestDox("L'accueil mène l'organisateur à la connexion")]
    public function testTheHomeLeadsTheOrganizerToTheLogin(): void
    {
        $client = self::createClient();
        $client->request('GET', '/');

        self::assertSelectorExists('a[href="/connexion"]');
    }
}
