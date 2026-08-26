<?php

declare(strict_types=1);

namespace App\Module\Core\Twig;

use App\Module\Core\Domain\Avatar;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * La base stocke la clé de l'avatar, les écrans affichent son glyphe.
 */
final class AvatarExtension extends AbstractExtension
{
    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('avatar_glyph', Avatar::glyph(...)),
        ];
    }
}
