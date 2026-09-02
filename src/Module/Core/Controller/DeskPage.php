<?php

declare(strict_types=1);

namespace App\Module\Core\Controller;

use App\Module\Core\Entity\Event;
use App\Module\Core\Security\EventVoter;
use App\Module\Core\Service\EventFinder;
use Symfony\Component\HttpFoundation\Response;

/**
 * Le tronc commun des écrans du desk tenus par Core : la partie existe, ce
 * téléphone y est entré, et il a donné le mot de passe (doc/10-securite.md).
 *
 * Un téléphone inconnu repart à l'entrée, un joueur sans mot de passe repart
 * au mot de passe — jamais un 403 sec, qui ne dirait pas quoi faire à
 * quelqu'un debout dans la salle.
 *
 * Un trait plutôt qu'une classe de base : ces contrôleurs héritent déjà
 * d'`AbstractController`, et Duels a le sien
 * (`Duels\Controller\DeskController`) pour les mêmes raisons — les deux
 * modules ne se traversent pas (doc/01-architecture.md §3.4).
 */
trait DeskPage
{
    protected const string CODE = '[A-Za-z0-9_-]{1,16}';

    /**
     * @param callable(Event): Response $then
     */
    protected function onDesk(EventFinder $events, string $code, callable $then): Response
    {
        $event = $events->joinable($code);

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
}
