<?php

declare(strict_types=1);

namespace App\Module\Core\Controller;

use App\Module\Core\Service\EventFinder;
use App\Module\Core\Service\MasterScreen;
use App\Module\Core\Service\ScreenTheme;
use App\Shared\Realtime\Subscription;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * L'écran maître : ce que la salle regarde au mur (doc/05-flow-invitation.md
 * §6 pour le lobby, doc/14-design-brief.md §6.2 à §6.4 pour le reste).
 *
 * Ce n'est pas un participant : il n'a ni session ni cookie de partie, et
 * doit survivre à un rechargement sans qu'on le reconnecte. Le MVP le protège
 * par un jeton posé dans `.env` — la cible (JWT de portée `master:{eventId}`,
 * révocable par `master_token_version`) attend un tableau de bord
 * organisateur, que le MVP ne construit pas.
 *
 * L'écran est en lecture seule : aucune route d'écriture n'accepte ce jeton,
 * et il n'a pas un bouton (doc/14-design-brief.md §5.2). **Il ne choisit pas
 * non plus sa vue** : il obéit à celle qui vit sur la partie, que le
 * commissaire l'ait posée depuis son desk ou qu'un moment du programme l'y ait
 * mise tout seul (MVP-18b, ADR-020). Une seule route les rend toutes — ce qui
 * garantit qu'un vidéoprojecteur rallumé retrouve exactement ce qu'il
 * montrait.
 *
 * Il ne choisit pas non plus son **mode d'affichage** : clair le jour, sombre
 * la nuit, sauf si le commissaire l'a forcé depuis « L'écran » (#139).
 */
final class MasterController extends AbstractController
{
    public function __construct(
        private readonly EventFinder $events,
        private readonly MasterScreen $screen,
        private readonly Subscription $subscription,
        private readonly ScreenTheme $theme,
        #[Autowire('%env(BETCLASH_MASTER_TOKEN)%')]
        private readonly string $token,
    ) {
    }

    #[Route('/e/{code}/master', name: 'master', requirements: ['code' => '[A-Za-z0-9_-]{1,16}'], methods: ['GET'])]
    public function __invoke(string $code, Request $request): Response
    {
        $event = $this->events->joinable($code);

        // Un jeton absent ou faux répond comme un code inconnu : qui essaie au
        // hasard n'apprend pas qu'il a trouvé la bonne partie.
        if (null === $event || '' === $this->token || !\hash_equals($this->token, $request->query->getString('t'))) {
            return $this->render('player/unknown-code.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND));
        }

        return $this->render('master/screen.html.twig', [
            'event' => $event,
            'view' => $event->getMasterView(),
            'screen' => $this->screen->body($event),
            'topics' => $this->subscription->forMaster($request, $event->getId()),
            // Le mur résout son mode sans la requête : celle-ci porte le
            // cookie du navigateur qui l'ouvre, et personne ne choisit pour le
            // mur (#139).
            'display' => $this->theme->onWall($event),
        ]);
    }
}
