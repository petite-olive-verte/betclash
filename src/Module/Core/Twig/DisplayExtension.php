<?php

declare(strict_types=1);

namespace App\Module\Core\Twig;

use App\Module\Core\Service\ScreenTheme;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Le défaut d'affichage du gabarit commun (#139) : le téléphone, le desk et
 * les pages d'avant l'entrée.
 *
 * Le mur ne passe pas par là — son contrôleur et son publieur lui passent son
 * propre affichage, qui ne lit aucune requête.
 */
final class DisplayExtension extends AbstractExtension
{
    public function __construct(private readonly ScreenTheme $theme)
    {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('display_on_device', $this->theme->onDevice(...)),
        ];
    }
}
