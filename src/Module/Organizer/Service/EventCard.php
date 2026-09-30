<?php

declare(strict_types=1);

namespace App\Module\Organizer\Service;

/**
 * Une carte de « Mes évènements » (#170), telle que la maquette la dessine :
 * l'état, le nom, les dates, une ligne de méta, et le geste qui convient.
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
    ) {
    }
}
