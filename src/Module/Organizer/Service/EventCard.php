<?php

declare(strict_types=1);

namespace App\Module\Organizer\Service;

/**
 * Une carte de « Mes évènements » (#170), telle que la maquette la dessine :
 * l'état, le nom, les dates, une ligne de méta, et le geste qui convient.
 * Un brouillon porte en plus l'étape de l'assistant où le reprendre (#172),
 * et la partie d'un autre le rôle que ce compte y tient (#174). La sienne,
 * tant qu'elle n'est pas lancée, se supprime (#253).
 */
final readonly class EventCard
{
    public const string TONE_DRAFT = 'draft';

    public const string TONE_OPEN = 'open';

    public const string TONE_RUNNING = 'running';

    public const string TONE_OVER = 'over';

    public function __construct(
        public string $code,
        public string $name,
        public string $state,
        public string $tone,
        public string $dates,
        public string $meta,
        public string $action,
        public ?string $resumeStep = null,
        public ?string $role = null,
        // Supprimable (#253) : une partie de ce compte, pas encore lancée.
        public bool $discardable = false,
    ) {
    }
}
