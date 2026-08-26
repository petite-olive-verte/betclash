<?php

declare(strict_types=1);

namespace App\Module\Core\Twig;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Le QR de l'écran maître, rendu en SVG inline : pas de fichier à écrire, pas
 * de requête de plus, et il reste net sur un vidéoprojecteur
 * (doc/05-flow-invitation.md §2).
 */
final class QrCodeExtension extends AbstractExtension
{
    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('qr_svg', $this->svg(...), ['is_safe' => ['html']]),
        ];
    }

    public function svg(string $url, int $taille = 260): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle($taille, 1), new SvgImageBackEnd())))
            ->writeString($url);

        // La déclaration XML n'a rien à faire au milieu d'un document HTML.
        return \preg_replace('#^<\?xml[^>]*\?>\s*#', '', $svg) ?? $svg;
    }
}
