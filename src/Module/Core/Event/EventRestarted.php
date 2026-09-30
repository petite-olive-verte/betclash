<?php

declare(strict_types=1);

namespace App\Module\Core\Event;

use Symfony\Component\Uid\Uuid;

/**
 * La partie a été relancée : une partie neuve a repris les joueurs, l'ancienne
 * est archivée (#147).
 *
 * Core a recopié ce qui est à lui — le programme, les participants, leurs
 * sessions — et s'arrête là. Ce que chaque module doit à la partie neuve, il
 * l'écrit lui-même en écoutant ceci (doc/01-architecture.md §3.4) : Betting
 * rend à chacun sa cagnotte de départ, Games recopie son catalogue.
 *
 * Le message porte les deux parties, parce que recopier demande de lire
 * l'ancienne. Il ne porte pas la table des homologues : un module qui en a
 * besoin retrouve le joueur par sa clé de pseudo, qui est la même de part et
 * d'autre, et `Participant` est l'une des deux entités de tronc commun qu'il
 * a le droit de lire.
 *
 * Il est émis **après** le commit de la copie : un écouteur qui échoue laisse
 * une partie neuve jouable, pas une partie à moitié montée.
 */
final readonly class EventRestarted
{
    public function __construct(
        public Uuid $previousEventId,
        public Uuid $eventId,
    ) {
    }
}
