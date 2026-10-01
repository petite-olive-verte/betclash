<?php

declare(strict_types=1);

namespace App\Module\Organizer\Controller;

use App\Module\Organizer\Domain\Appearance;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Clair, sombre ou auto, sur les pages web de l'organisateur.
 *
 * Le choix part dans un cookie que les gabarits relisent au rendu suivant,
 * comme le thème du téléphone (#139) : l'attribut est posé dès le premier
 * octet. La route est publique, parce que la page de connexion porte le
 * même sélecteur.
 */
final class AppearanceController extends AbstractController
{
    #[Route('/affichage', name: 'organizer_appearance', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        $payload = $request->getPayload();
        $response = $this->redirect(self::back($payload->getString('back')) ?? $this->generateUrl('organizer_login'));

        // Un jeton périmé ou une valeur forgée : on revient à la page sans
        // rien changer. Il n'y a pas d'écran d'erreur à montrer pour ça.
        $appearance = Appearance::tryFrom($payload->getString('appearance'));

        if (null === $appearance || !$this->isCsrfTokenValid('organizer_appearance', $payload->getString('_csrf_token'))) {
            return $response;
        }

        $response->headers->setCookie(
            Cookie::create(Appearance::COOKIE, $appearance->value)
                ->withExpires(new \DateTimeImmutable(Appearance::LIFETIME))
                ->withPath('/')
                ->withHttpOnly(true)
                ->withSecure($request->isSecure())
                ->withSameSite(Cookie::SAMESITE_LAX),
        );

        return $response;
    }

    /**
     * La page d'où vient le geste, si c'est bien un chemin de ce site : un
     * `//ailleurs.example` ferait de ce formulaire une redirection ouverte.
     */
    private static function back(string $path): ?string
    {
        return 1 === \preg_match('#^/(?![/\\\\])[^\\\\\s]*$#', $path) ? $path : null;
    }
}
