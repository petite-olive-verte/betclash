<?php

declare(strict_types=1);

namespace App\Module\Organizer\Controller;

use App\Module\Core\Entity\User;
use App\Module\Organizer\Service\EventAccess;
use App\Module\Organizer\Service\MyEvents;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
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
        private readonly EventAccess $access,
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
        $event = $this->access->managed($code, $this->organizer());

        return $this->render('organizer/event.html.twig', [
            'event' => $event,
            // L'URL signée du mur : l'organisateur l'ouvre sur l'ordinateur
            // branché au projecteur, sans avoir à connaître le jeton.
            'master_url' => $this->generateUrl('master', ['code' => $event->getJoinCode()->value, 't' => $this->masterToken], UrlGeneratorInterface::ABSOLUTE_URL),
            'join_url' => $this->generateUrl('join', ['code' => $event->getJoinCode()->value], UrlGeneratorInterface::ABSOLUTE_URL),
            'owner' => $event->isOwnedBy($this->organizer()),
        ]);
    }

    private function organizer(): User
    {
        $user = $this->getUser();
        \assert($user instanceof User);

        return $user;
    }
}
