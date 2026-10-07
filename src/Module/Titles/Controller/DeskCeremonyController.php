<?php

declare(strict_types=1);

namespace App\Module\Titles\Controller;

use App\Module\Core\Entity\Event;
use App\Module\Core\Security\EventVoter;
use App\Module\Core\Service\EventFinder;
use App\Module\Games\Contract\BestGameReaderInterface;
use App\Module\Titles\Contract\CeremonyReaderInterface;
use App\Module\Titles\Service\RevealNextTitle;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * L'onglet « Cérémonie » du desk (MVP-24, doc/14-design-brief.md §6.5) : un
 * bouton, appuyé cinq fois, du plus modeste des titres au champion absolu.
 *
 * Un appui découvre **un titre entier**, podium compris : le plan MVP coupe la
 * révélation place par place (doc/13-tickets.md §1, « sans chorégraphie »).
 *
 * Le formulaire poste la position que le desk croit venir, et non « le
 * suivant » : c'est ce qui rend le double appui inoffensif un soir de fête,
 * l'écran tactile étant tenu à bout de bras au milieu de la salle.
 */
final class DeskCeremonyController extends AbstractController
{
    private const string CODE = '[A-Za-z0-9_-]{1,16}';

    public function __construct(
        private readonly EventFinder $events,
        private readonly CeremonyReaderInterface $ceremony,
        private readonly RevealNextTitle $reveal,
        private readonly BestGameReaderInterface $bestGame,
    ) {
    }

    #[Route('/e/{code}/desk/ceremony', name: 'desk_ceremony', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function ceremony(string $code): Response
    {
        return $this->onDesk($code, fn (Event $event): Response => $this->page($event));
    }

    #[Route('/e/{code}/desk/ceremony/reveal', name: 'desk_ceremony_reveal', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function revealNext(string $code, Request $request): Response
    {
        return $this->onDesk($code, function (Event $event) use ($request): Response {
            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($event, 'Le formulaire a expiré. Recommence.');
            }

            // Un appui sur une position déjà découverte ne dit rien de plus au
            // commissaire : le titre est au mur, et l'écran le montre déjà.
            ($this->reveal)($event, $request->getPayload()->getInt('position'));

            return $this->redirectToRoute('desk_ceremony', ['code' => $event->getJoinCode()->value]);
        });
    }

    /**
     * Le tronc commun des écrans du desk, repris de `Duels\Controller\
     * DeskController` : la partie existe, ce téléphone y est entré, et il a
     * donné le mot de passe (doc/10-securite.md). Jamais un 403 sec, qui ne
     * dirait pas quoi faire à quelqu'un debout dans la salle.
     *
     * Recopié plutôt que partagé : le trait équivalent vit dans `Core`, et un
     * module ne traverse pas un autre (doc/01-architecture.md §3.4). C'est le
     * choix que Duels et Teams ont déjà fait.
     *
     * @param callable(Event): Response $then
     */
    private function onDesk(string $code, callable $then): Response
    {
        $event = $this->events->joinable($code);

        if (!$event instanceof Event) {
            return $this->render('player/unknown-code.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND));
        }

        if (!$this->isGranted(EventVoter::PARTICIPANT, $event)) {
            return $this->redirectToRoute('join', ['code' => $event->getJoinCode()->value]);
        }

        if (!$this->isGranted(EventVoter::STAFF, $event)) {
            return $this->redirectToRoute('staff', ['code' => $event->getJoinCode()->value]);
        }

        return $then($event);
    }

    private function page(Event $event, ?string $error = null): Response
    {
        return $this->render('desk/ceremony.html.twig', [
            'event' => $event,
            'titles' => $this->ceremony->titles($event),
            'left' => $this->ceremony->left($event),
            'next' => $this->ceremony->next($event),
            // Le jeu élu, que ni le mur ni les téléphones ne nomment avant le
            // titre Meilleur créateur (#255) : le commissaire, lui, prépare
            // la remise. Un scrutin encore ouvert ne dit rien de plus.
            'elected' => $this->bestGame->ballot($event)?->elected,
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}
