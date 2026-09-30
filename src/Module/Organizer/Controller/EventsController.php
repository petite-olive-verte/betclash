<?php

declare(strict_types=1);

namespace App\Module\Organizer\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * « Mes évènements » (#170) : là où le lien magique dépose l'organisateur.
 */
final class EventsController extends AbstractController
{
    #[Route('/evenements', name: 'organizer_events', methods: ['GET'])]
    public function __invoke(): Response
    {
        return $this->render('organizer/events.html.twig');
    }
}
