<?php

declare(strict_types=1);

namespace App\Controller;

use App\Shared\Ops\HealthCheck;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * « Est-ce que cette installation sert ? », en une requête (MVP-28, #29).
 *
 * C'est la route que surveille la pile de production, et la cible du smoke
 * test de `doc/09-ci-cd.md` §3.4 — la page d'accueil répondait 200 avec une
 * base morte et un hub muet.
 *
 * Elle est publique et ne décide de rien : le verdict est celui des sondes, le
 * code HTTP celui du rapport. Rien d'autre ne sort d'ici — ni version, ni SHA,
 * ni un mot de l'évènement.
 */
final class HealthController extends AbstractController
{
    public function __construct(private readonly HealthCheck $health)
    {
    }

    #[Route('/health', name: 'health', methods: ['GET'])]
    public function __invoke(): Response
    {
        $report = $this->health->report();

        $response = new JsonResponse($report->payload(), $report->statusCode());

        // Une surveillance lit l'état de l'instant : un intermédiaire qui
        // garderait la réponse annoncerait une installation en forme après sa
        // panne.
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
