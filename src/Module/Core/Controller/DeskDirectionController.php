<?php

declare(strict_types=1);

namespace App\Module\Core\Controller;

use App\Module\Betting\Contract\MarketLocatorInterface;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\Exception\InvalidPhase;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Core\Service\EventFinder;
use App\Module\Core\Service\RecoveryLink;
use App\Module\Core\Service\WithdrawParticipant;
use App\Module\Duels\Contract\PendingDuelsReaderInterface;
use App\Module\Teams\Contract\PendingTeamMatchesReaderInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * L'onglet « Direction » du desk (MVP-19, artboard « Desk · Direction ») : où
 * en est le programme, et les trois gestes qui touchent aux personnes.
 *
 * Lancer la partie et passer de phase en phase ; déclarer un forfait ; donner
 * un nouveau lien à qui a perdu sa session. L'écran dit **avant** ce que le
 * passage de phase fera tomber — les duels qu'on ne jouera plus — parce que
 * c'est irréversible et que le commissaire confirme en connaissance de cause
 * (doc/03-flow-partie.md §2).
 *
 * Il n'y a pas de bouton « clore la partie » : un évènement `finished` sort de
 * `EventFinder::joinable()`, et le desk, le mur et tous les téléphones
 * deviendraient introuvables d'un seul geste.
 */
final class DeskDirectionController extends AbstractController
{
    use DeskPage;

    public function __construct(
        private readonly EventFinder $events,
        private readonly ParticipantRepository $participants,
        private readonly PendingDuelsReaderInterface $pending,
        private readonly PendingTeamMatchesReaderInterface $pendingMatches,
        private readonly MarketLocatorInterface $markets,
        private readonly ChangePhase $changePhase,
        private readonly WithdrawParticipant $withdraw,
        private readonly RecoveryLink $links,
    ) {
    }

    #[Route('/e/{code}/desk/direction', name: 'desk_direction', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function direction(string $code): Response
    {
        return $this->onDesk($this->events, $code, fn (Event $event): Response => $this->page($event));
    }

    #[Route('/e/{code}/desk/direction/phase', name: 'desk_direction_phase', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function phase(string $code, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($request): Response {
            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($event, 'Le formulaire a expiré. Recommence.');
            }

            try {
                if (EventStatus::Open === $event->getStatus()) {
                    $this->changePhase->start($event);
                } else {
                    $this->changePhase->next($event);
                }
            } catch (InvalidPhase $refusal) {
                // Un refus de programme est une situation de salle — pas assez
                // de monde, plus de phase après — pas un incident : son message
                // est écrit pour être montré tel quel.
                return $this->page($event, $refusal->getMessage());
            }

            return $this->back($event);
        });
    }

    #[Route('/e/{code}/desk/direction/forfeit', name: 'desk_direction_forfeit', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function forfeit(string $code, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($request): Response {
            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($event, 'Le formulaire a expiré. Recommence.');
            }

            $participant = $this->participantOf($event, $request->getPayload()->getString('participant'));

            if (!$participant instanceof Participant) {
                return $this->page($event, 'Ce joueur n\'est pas dans cette partie.');
            }

            ($this->withdraw)($participant);

            return $this->back($event);
        });
    }

    #[Route('/e/{code}/desk/direction/link', name: 'desk_direction_link', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function link(string $code, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($request): Response {
            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($event, 'Le formulaire a expiré. Recommence.');
            }

            $participant = $this->participantOf($event, $request->getPayload()->getString('participant'));

            if (!$participant instanceof Participant) {
                return $this->page($event, 'Ce joueur n\'est pas dans cette partie.');
            }

            // Le lien n'est pas redirigé : il ne survivrait pas au rechargement,
            // et le commissaire a le QR sous les yeux le temps qu'on le scanne.
            return $this->page($event, recovery: $participant, url: $this->links->issue($participant));
        });
    }

    private function back(Event $event): Response
    {
        return $this->redirectToRoute('desk_direction', ['code' => $event->getJoinCode()->value]);
    }

    private function participantOf(Event $event, string $id): ?Participant
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        $participant = $this->participants->find(Uuid::fromString($id));

        return $participant instanceof Participant && $participant->getEvent()->getId()->equals($event->getId())
            ? $participant
            : null;
    }

    /**
     * La page de l'onglet. Un refus la re-rend avec son message, en 422.
     */
    private function page(Event $event, ?string $error = null, ?Participant $recovery = null, ?string $url = null): Response
    {
        $following = $this->changePhase->following($event);
        $active = $event->getActivePhase();

        // Ce que la clôture emporterait, et que le commissaire lit avant
        // d'appuyer : les duels qui ne se joueront pas, et les marchés qu'on
        // rembourserait avec eux. La cascade passant par les duels, ce sont
        // les marchés de ces duels-là — ouverts comme fermés, un marché fermé
        // au coup d'envoi rendant ses mises tout autant.
        $doomed = null === $active ? [] : $this->pending->pendingDuelIds($active->getId());
        // Le dimanche, ce sont des matchs d'équipe et non des duels que la
        // clôture emporte. Les deux comptes s'additionnent plutôt que de se
        // choisir : le commissaire lit ce qui tombera, pas ce que la phase
        // active laisse deviner (MVP-21).
        $doomedMatches = null === $active ? [] : $this->pendingMatches->pendingTeamMatchIds($active->getId());

        return $this->render('desk/direction.html.twig', [
            'event' => $event,
            'active' => $active,
            'following' => $following,
            'losses' => \count($doomed) + \count($doomedMatches),
            'refunded' => ([] === $doomed ? 0 : $this->markets->countRefundableMarketsOfDuels($event, $doomed))
                + ([] === $doomedMatches ? 0 : $this->markets->countRefundableMarketsOfTeamMatches($event, $doomedMatches)),
            'participants' => $this->participants->roster($event),
            'recovery' => $recovery,
            'recoveryUrl' => $url,
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}
