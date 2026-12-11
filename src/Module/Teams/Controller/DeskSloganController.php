<?php

declare(strict_types=1);

namespace App\Module\Teams\Controller;

use App\Module\Core\Controller\DeskPage;
use App\Module\Core\Entity\Event;
use App\Module\Core\Service\EventFinder;
use App\Module\Teams\Domain\Exception\InvalidTeam;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Repository\TeamRepository;
use App\Module\Teams\Service\WriteSlogan;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Les slogans au desk (#279) : le commissaire les lit tous, et en corrige un
 * (une faute de frappe, un slogan déplacé). La correction suit les règles
 * d'un membre : la phase ouverte, 1 à 140 caractères.
 */
final class DeskSloganController extends AbstractController
{
    use DeskPage;

    private const string UUID = '[0-9a-fA-F-]{36}';

    public function __construct(
        private readonly EventFinder $events,
        private readonly TeamRepository $teams,
        private readonly WriteSlogan $writeSlogan,
    ) {
    }

    #[Route('/e/{code}/desk/slogans', name: 'desk_slogans', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function list(string $code): Response
    {
        return $this->onDesk($this->events, $code, fn (Event $event): Response => $this->page($event));
    }

    #[Route('/e/{code}/desk/slogans/{teamId}', name: 'desk_slogan_correct', requirements: ['code' => self::CODE, 'teamId' => self::UUID], methods: ['POST'])]
    public function correct(string $code, string $teamId, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($teamId, $request): Response {
            $team = Uuid::isValid($teamId) ? $this->teams->find(Uuid::fromString($teamId)) : null;

            if (!$team instanceof Team || !$team->getEvent()->getId()->equals($event->getId())) {
                return $this->redirectToRoute('desk_slogans', ['code' => $event->getJoinCode()->value]);
            }

            $payload = $request->getPayload();
            $slogan = $payload->getString('slogan');

            if (!$this->isCsrfTokenValid('desk', $payload->getString('_csrf_token'))) {
                return $this->page($event, 'Le formulaire a expiré. Recommence.', $team, $slogan);
            }

            try {
                $this->writeSlogan->byDesk($team, $slogan);
            } catch (InvalidTeam $refusal) {
                return $this->page($event, $refusal->getMessage(), $team, $slogan);
            }

            return $this->redirectToRoute('desk_slogans', ['code' => $event->getJoinCode()->value]);
        });
    }

    /** La section ; un refus la re-rend en 422, la saisie gardée sous l'équipe visée. */
    private function page(Event $event, ?string $error = null, ?Team $failed = null, ?string $typed = null): Response
    {
        return $this->render('desk/slogans.html.twig', [
            'event' => $event,
            'teams' => $this->teams->ofEvent($event),
            'error' => $error,
            'failed' => $failed?->getId()->toRfc4122(),
            'typed' => $typed,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}
