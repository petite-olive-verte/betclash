<?php

declare(strict_types=1);

namespace App\Module\Duels\Controller;

use App\Module\Core\Entity\Event;
use App\Module\Core\Service\EventFinder;
use App\Module\Duels\Domain\Exception\InvalidRound;
use App\Module\Duels\Domain\Exception\PairingImpossible;
use App\Module\Duels\Domain\RoundPreview;
use App\Module\Duels\Repository\RoundRepository;
use App\Module\Duels\Service\GenerateRound;
use App\Module\Duels\Service\PublishRound;
use App\Module\Duels\Service\UnplayedGames;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Le desk du commissaire, réduit à ce que MVP-13 lui doit : la liste des
 * tours, le formulaire qui en compose un — sur le jeu qu'il choisit (#99) — et
 * l'aperçu qu'il publie (artboard « Desk · Générer le tour »).
 *
 * L'aperçu ne s'écrit pas en base : il vit dans la session du desk, entre le
 * geste qui le compose et celui qui le publie. Un tour qu'on n'a pas publié
 * ne laisse donc aucune ligne derrière lui — on régénère, on ne nettoie pas.
 *
 * Le reste de la direction — changer de phase, annuler un duel, un forfait —
 * arrive avec MVP-19.
 */
final class DeskRoundController extends DeskController
{
    public function __construct(
        EventFinder $events,
        private readonly RoundRepository $rounds,
        private readonly GenerateRound $generateRound,
        private readonly PublishRound $publishRound,
        private readonly UnplayedGames $unplayedGames,
    ) {
        parent::__construct($events);
    }

    #[Route('/e/{code}/desk', name: 'desk', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function rounds(string $code, Request $request): Response
    {
        return $this->onDesk($code, fn (Event $event): Response => $this->page($request, $event));
    }

    #[Route('/e/{code}/desk/round', name: 'desk_round_generate', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function generate(string $code, Request $request): Response
    {
        return $this->onDesk($code, function (Event $event) use ($request): Response {
            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($request, $event, 'Le formulaire a expiré. Recommence.');
            }

            try {
                $preview = ($this->generateRound)($event, $request->getPayload()->getString('game'));
            } catch (InvalidRound|PairingImpossible $refusal) {
                // Un refus d'apparier est une situation de salle — pas assez
                // de joueurs, catalogue trop court — pas un incident : son
                // message est écrit pour être montré tel quel.
                return $this->page($request, $event, $refusal->getMessage());
            }

            $request->getSession()->set($this->slot($event), $preview);

            return $this->redirectToRoute('desk_round_preview', ['code' => $event->getJoinCode()->value]);
        });
    }

    #[Route('/e/{code}/desk/round/preview', name: 'desk_round_preview', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function preview(string $code, Request $request): Response
    {
        return $this->onDesk($code, function (Event $event) use ($request): Response {
            $preview = $this->stored($request, $event);

            if (!$preview instanceof RoundPreview) {
                return $this->redirectToRoute('desk', ['code' => $event->getJoinCode()->value]);
            }

            return $this->render('desk/preview.html.twig', [
                'event' => $event,
                'preview' => $preview,
            ]);
        });
    }

    #[Route('/e/{code}/desk/round/publish', name: 'desk_round_publish', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function publish(string $code, Request $request): Response
    {
        return $this->onDesk($code, function (Event $event) use ($request): Response {
            $preview = $this->stored($request, $event);

            if (!$preview instanceof RoundPreview) {
                return $this->redirectToRoute('desk', ['code' => $event->getJoinCode()->value]);
            }

            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($request, $event, 'Le formulaire a expiré. Recommence.');
            }

            try {
                ($this->publishRound)($event, $preview);
            } catch (InvalidRound $refusal) {
                return $this->page($request, $event, $refusal->getMessage());
            }

            // L'aperçu a fait son office : le tour est en base, il n'a plus
            // rien à dire — et le garder ferait republier au rechargement.
            $request->getSession()->remove($this->slot($event));

            return $this->redirectToRoute('desk', ['code' => $event->getJoinCode()->value]);
        });
    }

    /**
     * La liste des tours, dans tous ses états, et les jeux qu'il reste à jouer
     * — un tour se joue à un jeu, donc c'est cette liste qui dit combien de
     * tours restent. Un refus la re-rend avec son message, en 422.
     */
    private function page(Request $request, Event $event, ?string $error = null): Response
    {
        return $this->render('desk/rounds.html.twig', [
            'event' => $event,
            'rounds' => $this->rounds->of($event),
            'unplayed' => $this->unplayedGames->of($event),
            // Ce qui empêche de générer, dit avec les mots du refus : l'écran
            // ne réécrit pas de son côté ce que la garde sait déjà dire.
            'obstacle' => $this->unplayedGames->obstacle($event),
            'preview' => $this->stored($request, $event),
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    private function stored(Request $request, Event $event): ?RoundPreview
    {
        $preview = $request->getSession()->get($this->slot($event));

        return $preview instanceof RoundPreview ? $preview : null;
    }

    /**
     * Un aperçu par partie : deux évènements ne se marchent pas dessus.
     *
     * Le nom porte sa version : un aperçu sérialisé avant #99 n'a pas de jeu, et
     * le relire jetterait une erreur sur une propriété non initialisée. Changer
     * de nom le laisse mourir dans la session plutôt qu'au visage du desk.
     */
    private function slot(Event $event): string
    {
        return 'duels.preview.game.'.$event->getId()->toRfc4122();
    }
}
