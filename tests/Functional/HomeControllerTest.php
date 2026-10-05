<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * L'accueil n'a pas d'écran à lui : les joueurs entrent par le lien ou le QR de
 * leur partie (`/j/{code}`), et qui tape l'adresse nue est un organisateur. Il
 * part donc droit à la connexion, qui l'envoie à ses évènements s'il est déjà
 * connecté.
 */
final class HomeControllerTest extends WebTestCase
{
    #[TestDox("L'accueil renvoie à la connexion de l'organisateur")]
    public function testTheHomeRedirectsToTheOrganizerLogin(): void
    {
        $client = self::createClient();
        $client->request('GET', '/');

        self::assertResponseRedirects('/connexion');
    }

    #[TestDox("La page où l'accueil mène répond et sert l'importmap")]
    public function testTheLandingPageRespondsAndServesTheImportmap(): void
    {
        $client = self::createClient();
        $client->followRedirects();
        $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('script[type="importmap"]');
    }
}
