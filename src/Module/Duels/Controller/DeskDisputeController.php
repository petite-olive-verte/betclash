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

    /**
     * L'écran qui dit ce que l'arrêt d'un duel engage, avant de l'arrêter
     * (#147).
     *
     * Un `GET`, comme celui de la Direction, et pour la même raison : Turbo
     * avale une réponse `200` rendue depuis un `POST`. Le premier appui est
     * donc un formulaire `GET` — le motif voyage dans l'adresse, et il est
     * public par construction (« visible de tous ») — ce qui rend l'écran
     * rechargeable sans boîte de dialogue de renvoi.
     */
    #[Route('/e/{code}/desk/disputes/engage', name: 'desk_dispute_engage', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function engage(string $code, Request $request): Response
    {
        return $this->onDesk($code, function (Event $event) use ($request): Response {
            $duel = $this->duelOf($event, $request->query->getString('duel'));

            if (!$duel instanceof Duel) {
                return $this->redirectToRoute('desk_disputes', ['code' => $event->getJoinCode()->value]);
            }

            $reason = \trim($request->query->getString('reason'));

            // Le motif est jugé **avant** l'écran de validation : il ne sert à
            // rien de faire confirmer un geste qu'on refusera ensuite, et le
            // commissaire garde son formulaire sous les yeux pour corriger.
            if ('' === $reason) {
                return $this->page($event, 'Un duel ne s\'annule pas sans motif : dis pourquoi.');
            }

            return $this->engagement($event, $duel, $reason, $request->query->getBoolean('replay'));
        });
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

            $reason = \trim($payload->getString('reason'));
            $replay = $payload->getBoolean('replay');

            if ('' === $reason) {
                return $this->page($event, 'Un duel ne s\'annule pas sans motif : dis pourquoi.');
            }

            // Un `POST` sans marqueur — un signet, un formulaire d'une version
            // d'avant — repart vers l'écran qui annonce plutôt que d'agir en
            // silence.
            if ('' === $payload->getString('engage')) {
                return $this->redirectToRoute('desk_dispute_engage', [
                    'code' => $event->getJoinCode()->value,
                    'duel' => $duel->getId()->toRfc4122(),
                    'reason' => $reason,
                    'replay' => $replay ? '1' : '',
                ]);
            }

            try {
                ($this->cancelDuel)($duel, $reason, $replay);
            } catch (InvalidDuel $refusal) {
                return $this->page($event, $refusal->getMessage());
            }

            return $this->redirectToRoute('desk_disputes', ['code' => $event->getJoinCode()->value]);
        });
    }

    /**
     * L'écran de validation de l'arrêt d'un duel : ce qu'il coûte à la salle,
     * et le motif relu.
     */
    private function engagement(Event $event, Duel $duel, string $reason, bool $replay): Response
    {
        $code = $event->getJoinCode()->value;

        return $this->render('desk/engage.html.twig', [
            'event' => $event,
            // `participantB` est nullable en base — un duel a pu perdre son
            // second camp — et le titre ne doit pas s'y casser.
            'title' => \sprintf(
                'Annuler %s — %s',
                $duel->getParticipantA()->getNickname(),
                $duel->getParticipantB()?->getNickname() ?? 'l\'adversaire',
            ),
            'engages' => [
                'Le duel s\'arrête : il ne sera pas joué, et il ne rapporte aucun point.',
                'Les mises de son marché sont rendues à ceux qui les ont posées.',
                'Motif, visible de tous : « '.$reason.' »',
                $replay ? 'Annoncé comme à rejouer.' : 'Annoncé sans rejeu.',
            ],
            'button' => 'Confirmer l\'annulation',
            // Arrêter un duel détruit : le bouton rouge, jamais l'or (#163).
            'danger' => true,
            'action' => $this->generateUrl('desk_dispute_cancel', ['code' => $code]),
            'back' => $this->generateUrl('desk_disputes', ['code' => $code]),
            'fields' => [
                'engage' => 'cancel',
                'duel' => $duel->getId()->toRfc4122(),
                'reason' => $reason,
                'replay' => $replay ? '1' : '',
            ],
            'error' => null,
        ]);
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
