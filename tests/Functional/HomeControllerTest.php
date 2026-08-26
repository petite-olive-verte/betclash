<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Le socle posé par MVP-01 doit rester debout : la page d'accueil répond, et
 * elle sert bien l'importmap (donc Turbo et Stimulus) attendue par AssetMapper.
 */
final class HomeControllerTest extends WebTestCase
{
    public function testLaPageDAccueilRepondEtSertLImportmap(): void
    {
        $client = self::createClient();
        $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('script[type="importmap"]');
    }
}
