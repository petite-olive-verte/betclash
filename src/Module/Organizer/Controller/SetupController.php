<?php

declare(strict_types=1);

namespace App\Module\Organizer\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * L'assistant de création d'un évènement (#172). La route existe dès #170
 * pour que « Créer un évènement » mène quelque part.
 */
final class SetupController extends AbstractController
{
    #[Route('/evenements/nouveau', name: 'organizer_event_new', methods: ['GET'])]
    public function new(): Response
    {
        return $this->render('organizer/setup/coming.html.twig');
    }
}
