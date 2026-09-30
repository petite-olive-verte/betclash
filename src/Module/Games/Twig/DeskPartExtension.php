<?php

declare(strict_types=1);

namespace App\Module\Games\Twig;

use App\Module\Games\Domain\GameFormat;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * La partie du desk qu'un format nomme : « Duel 1v1 » ou « Duel équipes », avec leur icône
 * (#149).
 *
 * Quatre pages l'écrivent — Les jeux, Les tours, Les duels, Les matchs — et
 * trois d'entre elles vivent dans des modules qui n'ont pas le droit
 * d'importer le domaine de Games (doc/01-architecture.md §3.4). Le gabarit,
 * lui, lit la même source par cette fonction : `desk_part('team').label`.
 */
final class DeskPartExtension extends AbstractExtension
{
    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('desk_part', static fn (string $format): GameFormat => GameFormat::from($format)),
        ];
    }
}
