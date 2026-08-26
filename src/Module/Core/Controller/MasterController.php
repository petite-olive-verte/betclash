<?php

declare(strict_types=1);

namespace App\Module\Core\Controller;

use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\EventFinder;
use App\Shared\Realtime\Subscription;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * L'écran maître : le support d'invitation de la salle, projeté au mur
 * (doc/05-flow-invitation.md §6, artboard « Maître · Lobby nominal »).
 *
 * Ce n'est pas un participant : il n'a ni session ni cookie de partie, et
 * doit survivre à un rechargement sans qu'on le reconnecte. Le MVP le protège
 * par un jeton posé dans `.env` — la cible (JWT de portée `master:{eventId}`,
 * révocable par `master_token_version`) attend un tableau de bord
 * organisateur, que le MVP ne construit pas.
 *
 * L'écran est en lecture seule : aucune route d'écriture n'accepte ce jeton.
 */
final class MasterController extends AbstractController
{
    public function __construct(
        private readonly EventFinder $events,
        private readonly ParticipantRepository $participants,
        private readonly Subscription $subscription,
        #[Autowire('%env(BETCLASH_MASTER_TOKEN)%')]
        private readonly string $jeton,
    ) {
    }

    #[Route('/e/{code}/master', name: 'maitre', requirements: ['code' => '[A-Za-z0-9_-]{1,16}'], methods: ['GET'])]
    public function __invoke(string $code, Request $request): Response
    {
        $event = $this->events->joinable($code);

        // Un jeton absent ou faux répond comme un code inconnu : qui essaie au
        // hasard n'apprend pas qu'il a trouvé la bonne partie.
        if (null === $event || '' === $this->jeton || !\hash_equals($this->jeton, $request->query->getString('t'))) {
            return $this->render('joueur/code-inconnu.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND));
        }

        $lobby = $this->participants->lobby($event);
        $lien = $this->generateUrl('rejoindre', ['code' => $event->getJoinCode()->value], UrlGeneratorInterface::ABSOLUTE_URL);

        return $this->render('maitre/lobby.html.twig', [
            'event' => $event,
            'lobby' => $lobby,
            'total' => \count($lobby),
            // Le QR encode l'URL complète ; l'écran, lui, l'affiche sans son
            // schéma — c'est ce qu'on tape à la main quand on n'a pas scanné.
            'lien' => $lien,
            'lienLisible' => \preg_replace('#^https?://#', '', $lien) ?? $lien,
            'topics' => $this->subscription->forMaster($request, $event->getId()),
        ]);
    }
}
