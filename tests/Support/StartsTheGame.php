<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Entity\Event;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Service\ChangePhase;

/**
 * Lancer la partie dans la mise en place d'un test (MVP-19b, #96).
 *
 * `OlympiadeFixtures::load()` laisse l'évènement `open` — l'état dans lequel on
 * rejoint — et c'est bien ainsi : le catalogue ne se modifie qu'avant le
 * lancement (ADR-017), et tout un pan de la suite en dépend. Mais depuis #96,
 * rien de ce qui touche aux points et aux jetons n'existe avant le lancement :
 * un test qui publie un tour ou pose une mise doit donc lancer la partie, comme
 * le commissaire le fait depuis la direction.
 *
 * Le geste passe par `ChangePhase`, jamais par `Event::start()` à la main :
 * c'est lui qui flushe et qui annonce `EventPhaseChanged`, donc c'est lui qui
 * met la partie dans l'état où la salle la trouve.
 */
trait StartsTheGame
{
    /** Idempotent : une partie déjà lancée ne se relance pas. */
    protected static function startTheGame(Event $event): void
    {
        if ($event->isRunning()) {
            return;
        }

        self::getContainer()->get(ChangePhase::class)->start($event);
    }

    /**
     * Le même geste depuis le code de partie, pour les tests de contrôleur qui
     * ne gardent que lui : le noyau redémarre entre deux requêtes, et une
     * entité gardée en propriété serait détachée.
     */
    protected static function startTheGameOf(string $code): void
    {
        $event = self::getContainer()->get(EventRepository::class)->findOneByJoinCode(JoinCode::fromString($code));

        if (!$event instanceof Event) {
            throw new \LogicException(\sprintf('Aucune partie ne porte le code %s.', $code));
        }

        self::startTheGame($event);
    }
}
