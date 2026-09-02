<?php

declare(strict_types=1);

namespace App\Module\Duels\Controller;

use App\Module\Core\Entity\Event;
use App\Module\Core\Service\EventFinder;
use App\Module\Duels\Domain\Exception\InvalidDuel;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Repository\DuelRepository;
use App\Module\Duels\Service\CancelDuel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * L'onglet « Litiges » du desk (MVP-19, artboard « Desk · Litiges ») : arrêter
 * un duel, avec un motif que toute la salle lira.
 *
 * Le motif est obligatoire — c'est ce qui rend la décision discutable plutôt
 * qu'arbitraire — et le commissaire dit si le duel est à rejouer. Les mises
 * repartent seules : `DuelCancelled` s'en charge du côté de Betting.
 *
 * Les trois autres boutons de l'artboard — corriger un score, une pénalité,
 * booster un marché — ne sont pas là : le MVP les coupe ou les renvoie à la
 * commande console (doc/13-tickets.md §1, MVP-26).
 */
final class DeskDisputeController extends DeskController
{
    public function __construct(
        EventFinder $events,
        private readonly DuelRepository $duels,
        private readonly CancelDuel $cancelDuel,
    ) {
        parent::__construct($events);
    }

    #[Route('/e/{code}/desk/disputes', name: 'desk_disputes', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function disputes(string $code): Response
    {
        return $this->onDesk($code, fn (Event $event): Response => $this->page($event));
    }

    #[Route('/e/{code}/desk/disputes/cancel', name: 'desk_dispute_cancel', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function cancel(string $code, Request $request): Response
    {
        return $this->onDesk($code, function (Event $event) use ($request): Response {
            $payload = $request->getPayload();

            if (!$this->isCsrfTokenValid('desk', $payload->getString('_csrf_token'))) {
                return $this->page($event, 'Le formulaire a expiré. Recommence.');
            }

            $duel = $this->duelOf($event, $payload->getString('duel'));

            if (!$duel instanceof Duel) {
                return $this->page($event, 'Ce duel n\'est pas dans cette partie.');
            }

            try {
                ($this->cancelDuel)($duel, $payload->getString('reason'), $payload->getBoolean('replay'));
            } catch (InvalidDuel $refusal) {
                return $this->page($event, $refusal->getMessage());
            }

            return $this->redirectToRoute('desk_disputes', ['code' => $event->getJoinCode()->value]);
        });
    }

    private function duelOf(Event $event, string $id): ?Duel
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        $duel = $this->duels->find(Uuid::fromString($id));

        return $duel instanceof Duel && $duel->getEvent()->getId()->equals($event->getId()) ? $duel : null;
    }

    /**
     * La page de l'onglet : les duels qu'on peut encore arrêter, puis ceux
     * qu'on a arrêtés. Un duel réglé ne figure ni dans l'un ni dans l'autre —
     * son annulation reprend des gains versés, et passe par la commande
     * console (MVP-26).
     *
     * Les duels déjà annulés restent affichés avec leur motif et leur
     * « à rejouer » : la décision est publique, elle ne peut pas s'effacer
     * avec le formulaire qui l'a portée.
     */
    private function page(Event $event, ?string $error = null): Response
    {
        return $this->render('desk/disputes.html.twig', [
            'event' => $event,
            'duels' => $this->duels->cancellableOf($event),
            'cancelled' => $this->duels->cancelledOf($event),
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}
