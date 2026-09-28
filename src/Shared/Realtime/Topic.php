<?php

declare(strict_types=1);

namespace App\Shared\Realtime;

use Symfony\Component\Uid\Uuid;

/**
 * Les canaux Mercure, toujours préfixés par l'évènement (doc/07-temps-reel.md §2).
 * Le MVP n'en ouvre que six : le lobby, l'état de la partie, un duel, un
 * marché, le classement et le canal privé d'un participant. Les autres (feed,
 * desk, draft, cérémonie) arriveront avec les tickets qui les servent.
 *
 * Le préfixe est l'UUID de l'évènement, jamais le code de partie : le code
 * peut tourner, l'identifiant non.
 */
final class Topic
{
    /**
     * Un identifiant d'entité tient dans un segment d'URL : les deux canaux
     * variables s'autorisent donc par un gabarit d'URI (RFC 6570), que le hub
     * sait apparier sans qu'on ait à énumérer les duels ouverts.
     */
    private const string SELECTEUR_DUEL = 'duel/{duelId}';

    private const string MARKET_SELECTOR = 'market/{marketId}';

    private function __construct()
    {
    }

    public static function lobby(Uuid $eventId): string
    {
        return self::channel($eventId, 'lobby');
    }

    public static function state(Uuid $eventId): string
    {
        return self::channel($eventId, 'state');
    }

    public static function ranking(Uuid $eventId): string
    {
        return self::channel($eventId, 'ranking');
    }

    public static function duel(Uuid $eventId, Uuid $duelId): string
    {
        return self::channel($eventId, 'duel/'.$duelId->toRfc4122());
    }

    public static function market(Uuid $eventId, Uuid $marketId): string
    {
        return self::channel($eventId, 'market/'.$marketId->toRfc4122());
    }

    public static function participant(Uuid $eventId, Uuid $participantId): string
    {
        return self::channel($eventId, 'participant/'.$participantId->toRfc4122());
    }

    /**
     * La seule exception au préfixe : le battement que `/health` publie pour
     * prouver que le hub accepte encore nos publications (MVP-28, #29). Il ne
     * parle d'aucune partie, donc il n'en porte aucune.
     *
     * Il est privé, comme tout canal hors évènement : aucun jeton
     * d'abonnement ne le nomme — ils ne délivrent que des canaux préfixés par
     * l'évènement — donc aucun écran ne peut l'entendre.
     */
    public static function health(): string
    {
        return '/health';
    }

    /**
     * Ce qu'un écran de cette partie a le droit d'écouter sans être personne en
     * particulier. Le canal d'un participant n'y est jamais : il s'ajoute au
     * cas par cas, pour son propriétaire seul.
     *
     * @return list<string>
     */
    public static function publicSelectors(Uuid $eventId): array
    {
        return [
            self::lobby($eventId),
            self::state($eventId),
            self::ranking($eventId),
            self::channel($eventId, self::SELECTEUR_DUEL),
            self::channel($eventId, self::MARKET_SELECTOR),
        ];
    }

    /**
     * Un canal privé n'est distribué qu'aux abonnés dont le jeton le nomme :
     * c'est ce qui protège le solde et le ticket d'un joueur des autres
     * téléphones de la salle, et ce qui garde le battement de `/health` hors
     * de portée de tout écran.
     */
    public static function isPrivate(string $topic): bool
    {
        return self::health() === $topic
            || 1 === \preg_match('#^/event/[^/]+/participant/[^/]+$#', $topic);
    }

    private static function channel(Uuid $eventId, string $suffix): string
    {
        return '/event/'.$eventId->toRfc4122().'/'.$suffix;
    }
}
