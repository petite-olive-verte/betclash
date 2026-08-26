<?php

declare(strict_types=1);

namespace App\Shared\Realtime;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Mercure\Jwt\Grant;
use Symfony\Component\Uid\Uuid;

/**
 * Le jeton d'abonnement, délivré écran par écran (doc/07-temps-reel.md §4).
 * Chaque rendu pose un cookie signé qui nomme les canaux permis : on ne peut ni
 * écouter une autre partie, ni le canal privé d'un autre joueur.
 *
 * Le jeton de publication, lui, ne quitte jamais le serveur.
 */
final readonly class Subscription
{
    public function __construct(private Authorization $authorization)
    {
    }

    /**
     * L'écran joueur — et le desk, qui est un écran joueur promu : les canaux
     * de la partie, plus le sien. Le staff aura son propre canal quand le desk
     * en aura besoin (MVP-14).
     *
     * @return list<string> les canaux à écouter, qui sont exactement ceux permis
     */
    public function forPlayer(Request $request, Uuid $eventId, Uuid $participantId): array
    {
        return $this->grant($request, [
            ...Topic::publicSelectors($eventId),
            Topic::participant($eventId, $participantId),
        ]);
    }

    /**
     * L'écran maître ne reçoit que le public : il est projeté devant tout le
     * monde, il n'a rien à savoir du solde ni du ticket de qui que ce soit.
     *
     * @return list<string>
     */
    public function forMaster(Request $request, Uuid $eventId): array
    {
        return $this->grant($request, Topic::publicSelectors($eventId));
    }

    /**
     * @param list<string> $topics
     *
     * @return list<string>
     */
    private function grant(Request $request, array $topics): array
    {
        $this->authorization->setCookie($request, [new Grant([Grant::ACTION_SUBSCRIBE], $topics)]);

        return $topics;
    }
}
