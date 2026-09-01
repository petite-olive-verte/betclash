<?php

declare(strict_types=1);

namespace App\Module\Duels\Controller;

use App\Module\Core\Entity\Event;
use App\Module\Core\Security\EventVoter;
use App\Module\Core\Service\EventFinder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ce que les écrans du desk ont en commun : la partie existe, ce téléphone y
 * est entré, et il a donné le mot de passe (doc/10-securite.md).
 *
 * Le desk n'a pas de page publique. Un téléphone inconnu repart à l'entrée, un
 * joueur sans mot de passe repart au mot de passe — jamais un 403 sec, qui ne
 * dirait pas quoi faire à quelqu'un debout dans la salle.
 */
abstract class DeskController extends AbstractController
{
    protected const string CODE = '[A-Za-z0-9_-]{1,16}';

    public function __construct(
        protected readonly EventFinder $events,
    ) {
    }

    /**
     * @param callable(Event): Response $then
     */
    protected function onDesk(string $code, callable $then): Response
    {
        $event = $this->events->joinable($code);

        if (null === $event) {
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
}
