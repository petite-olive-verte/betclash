<?php

declare(strict_types=1);

namespace App\Module\Organizer\Controller;

use App\Module\Core\Domain\Exception\InvalidJoinCode;
use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\User;
use App\Module\Core\Repository\EventRepository;
use App\Module\Organizer\Service\MyEvents;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * « Mes évènements » (#170) : là où le lien magique dépose l'organisateur, et
 * la fiche de chacune de ses parties.
 */
final class EventsController extends AbstractController
{
    /** Le motif des autres routes à code : `JoinCode` tranche ensuite. */
    private const string CODE = '[A-Za-z0-9_-]{1,16}';

    public function __construct(
        private readonly MyEvents $myEvents,
        private readonly EventRepository $events,
        #[Autowire('%env(BETCLASH_MASTER_TOKEN)%')]
        private readonly string $masterToken,
    ) {
    }

    #[Route('/evenements', name: 'organizer_events', methods: ['GET'])]
    public function list(): Response
    {
        return $this->render('organizer/events.html.twig', ['cards' => $this->myEvents->of($this->organizer())]);
    }

    /**
     * La fiche d'une partie : son code, son QR, ses écrans. Le tableau de
     * bord de #175 la remplacera.
     */
    #[Route('/evenements/{code}', name: 'organizer_event', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function show(string $code): Response
    {
        $event = $this->mine($code);

        return $this->render('organizer/event.html.twig', [
            'event' => $event,
            // L'URL signée du mur : l'organisateur l'ouvre sur l'ordinateur
            // branché au projecteur, sans avoir à connaître le jeton.
            'master_url' => $this->generateUrl('master', ['code' => $event->getJoinCode()->value, 't' => $this->masterToken], UrlGeneratorInterface::ABSOLUTE_URL),
            'join_url' => $this->generateUrl('join', ['code' => $event->getJoinCode()->value], UrlGeneratorInterface::ABSOLUTE_URL),
        ]);
    }

    /** Une partie d'un autre compte n'existe pas, vue d'ici. */
    private function mine(string $code): Event
    {
        try {
            $event = $this->events->findOneByJoinCode(JoinCode::fromString($code));
        } catch (InvalidJoinCode) {
            $event = null;
        }

        if (null === $event || !$event->isOwnedBy($this->organizer())) {
            throw new NotFoundHttpException('Aucune de tes parties ne porte ce code.');
        }

        return $event;
    }

    private function organizer(): User
    {
        $user = $this->getUser();
        \assert($user instanceof User);

        return $user;
    }
}
