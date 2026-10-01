<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Le logo 1d (#213) : BET au-dessus de CLASH là où « BetClash » est la
 * marque, et l'icône B/C en favicon sur toutes les pages.
 */
final class BrandTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function brandedPages(): iterable
    {
        yield "l'accueil" => ['/'];
        yield 'la connexion organisateur' => ['/connexion'];
        yield "l'entrée dans une partie" => ['/j/{code}'];
        yield 'un code inconnu' => ['/j/ZZZZZZ'];
    }

    #[DataProvider('brandedPages')]
    #[TestDox('Le logo remplace le mot « BetClash » sur $page')]
    public function testThePageCarriesTheLogo(string $page): void
    {
        $this->client->request('GET', \str_replace('{code}', $this->code(), $page));

        self::assertSelectorExists('.logo[role="img"][aria-label="BetClash"]');
        self::assertSelectorTextSame('.logo .logo__bet', 'BET');
        self::assertSelectorTextSame('.logo .logo__clash', 'CLASH');
    }

    #[TestDox('Chaque page déclare le favicon SVG, son repli PNG et l\'icône iOS, et les fichiers existent')]
    public function testEveryPageDeclaresTheFavicon(): void
    {
        $this->client->request('GET', '/');

        $public = self::getContainer()->getParameter('kernel.project_dir').'/public';

        foreach ([
            'link[rel="icon"][type="image/svg+xml"]' => '/favicon.svg',
            'link[rel="icon"][type="image/png"]' => '/favicon-32.png',
            'link[rel="apple-touch-icon"]' => '/apple-touch-icon.png',
        ] as $selector => $href) {
            self::assertSelectorExists($selector.'[href="'.$href.'"]');
            self::assertFileExists($public.$href);
        }

        self::assertFileExists($public.'/favicon.ico');
    }

    private function code(): string
    {
        return self::getContainer()->get(OlympiadeFixtures::class)->load()->getJoinCode()->value;
    }
}
