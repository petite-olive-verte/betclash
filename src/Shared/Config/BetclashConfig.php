<?php

declare(strict_types=1);

namespace App\Shared\Config;

/**
 * `config/betclash.yaml`, typé. Le MVP n'a pas de système de modules : cet
 * objet tient lieu de configuration pour tous (doc/13-tickets.md §1).
 *
 * Les règles d'une partie n'y sont plus que **par défaut** (#171) : chaque
 * évènement porte les siennes (`Event::getRules()`), et c'est elles qu'on lit
 * pour régler un duel ou créditer des jetons. `defaultRules` ne sert qu'à en
 * donner à une partie qui naît.
 */
final readonly class BetclashConfig
{
    public function __construct(
        public EventConfig $event,
        public EventRules $defaultRules,
        public DisplayConfig $display,
    ) {
    }
}
