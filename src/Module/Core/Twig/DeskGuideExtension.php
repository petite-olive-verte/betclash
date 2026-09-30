<?php

declare(strict_types=1);

namespace App\Module\Core\Twig;

use App\Module\Core\Service\DeskGuide;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Le guide du desk dans les gabarits (#167) : la barre de chaque section
 * rappelle la prochaine étape, et Direction montre la liste entière. Une
 * fonction plutôt qu'une variable de contrôleur : la barre est incluse par
 * onze sections, et aucune ne devrait avoir à y penser.
 */
final class DeskGuideExtension extends AbstractExtension
{
    public function __construct(private readonly DeskGuide $guide)
    {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('desk_guide', $this->guide->of(...)),
        ];
    }
}
