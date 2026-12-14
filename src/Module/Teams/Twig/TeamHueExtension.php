<?php

declare(strict_types=1);

namespace App\Module\Teams\Twig;

use App\Module\Teams\Domain\TeamHue;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `team_hue(rang)` : la couleur d'une équipe, de 1 à 4 (#283). La règle est
 * dans {@see TeamHue} ; les gabarits en font la classe `team-hue--N`.
 */
final class TeamHueExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [new TwigFunction('team_hue', TeamHue::of(...))];
    }
}
