<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * L'adresse nue n'a pas d'écran à elle. Les joueurs entrent par le lien ou le
 * QR de leur partie (`/j/{code}`) ; qui tape l'adresse du site est un
 * organisateur, et la connexion l'envoie à ses évènements s'il l'est déjà.
 */
final class HomeController extends AbstractController
{
    #[Route('/', name: 'home', methods: ['GET'])]
    public function __invoke(): RedirectResponse
    {
        return $this->redirectToRoute('organizer_login');
    }
}
