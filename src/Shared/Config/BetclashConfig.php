<?php

declare(strict_types=1);

namespace App\Shared\Config;

/**
 * `config/betclash.yaml`, typé. Le MVP n'a pas de système de modules : cet
 * objet tient lieu de configuration pour tous (doc/13-tickets.md §1).
 */
final readonly class BetclashConfig
{
    /**
     * @param list<string> $titles clés des titres décernés, dans l'ordre de révélation
     */
    public function __construct(
        public EventConfig $event,
        public DuelsConfig $duels,
        public TeamsConfig $teams,
        public BettingConfig $betting,
        public array $titles,
        public DisplayConfig $display,
    ) {
    }
}
