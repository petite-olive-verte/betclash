<?php

declare(strict_types=1);

namespace App\Shared\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Les icônes de l'appli (#165) : Lucide, comme la page publique de
 * l'évènement, et avec ses réglages — trait de 1,75 en épaisseur absolue,
 * `currentColor`, et une **clé sémantique** par notion plutôt qu'un nom de
 * dessin. Un gabarit écrit `icon('duel')`, jamais `icon('target')` : changer
 * de dessin pour une notion se fait ici, une fois.
 *
 * Les dessins sont ceux de `lucide-static` 1.34.0 — la version de
 * `lucide-react` du site —, copiés dans `assets/icons/lucide/` et rendus
 * **inline** : ni police d'icônes ni requête de plus, et la couleur suit le
 * texte, états compris.
 *
 * Une clé inconnue lève : une icône qui disparaît en silence est un bouton
 * qu'on ne reconnaît plus.
 */
final class IconExtension extends AbstractExtension
{
    /** Le trait de la page publique, en pixels, quelle que soit la taille. */
    private const float STROKE = 1.75;

    /** Clé sémantique → dessin Lucide. */
    public const array ICONS = [
        // Les notions du jeu — les clés de la page publique d'abord.
        'duel' => 'target',
        'team' => 'users',
        'match' => 'swords',
        'game' => 'dices',
        'bet' => 'coins',
        'medal' => 'medal',
        'trophy' => 'trophy',
        'award' => 'award',
        'vote' => 'vote',
        'rules' => 'book-open',
        'settings' => 'settings-2',
        'clock' => 'clock',
        // Les sections et les écrans.
        'rounds' => 'calendar-days',
        'screen' => 'tv',
        'direction' => 'compass',
        'dispute' => 'scale',
        'menu' => 'menu',
        'me' => 'user',
        'phone' => 'smartphone',
        'watch' => 'eye',
        'guide' => 'list-checks',
        'join' => 'user-plus',
        // Les pages de l'organisateur (#169).
        'mail' => 'mail',
        'logout' => 'log-out',
        'up' => 'arrow-up',
        'down' => 'arrow-down',
        'remove' => 'x',
        'grip' => 'grip-vertical',
        'light' => 'sun',
        'dark' => 'moon',
        'system' => 'monitor',
        // Les états d'un duel, d'un tour, d'un match.
        'pending' => 'clock',
        'live' => 'circle-play',
        'done' => 'circle-check',
        'cancelled' => 'ban',
        // Les gestes et les signaux.
        'lock' => 'lock',
        'empty' => 'inbox',
        'warning' => 'triangle-alert',
        'publish' => 'megaphone',
        'write' => 'pencil',
        'add' => 'plus',
        'check' => 'check',
        'next' => 'arrow-right',
        'more' => 'chevron-right',
        'shuffle' => 'shuffle',
        'restart' => 'rotate-ccw',
        'alert' => 'circle-alert',
        'info' => 'info',
        'flag' => 'flag',
        'play' => 'play',
        'timer' => 'timer',
    ];

    /** @var array<string, string> dessin => ses tracés, lus une fois */
    private array $drawings = [];

    public function __construct(private readonly string $directory)
    {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('icon', $this->icon(...), ['is_safe' => ['html']]),
        ];
    }

    /**
     * Le SVG d'une notion, à cette taille. Décoratif par défaut : l'icône
     * accompagne toujours un mot, qui dit la chose aux lecteurs d'écran.
     */
    public function icon(string $key, int $size = 18, string $class = ''): string
    {
        $name = self::ICONS[$key] ?? throw new \InvalidArgumentException(\sprintf('Aucune icône pour « %s ».', $key));
        // `absoluteStrokeWidth` de Lucide : le trait est donné en pixels, donc
        // ramené à la grille 24×24 du dessin.
        $stroke = \round(self::STROKE * 24 / $size, 3);

        return \sprintf(
            '<svg class="icon icon--%s%s" xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="%s" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">%s</svg>',
            $key,
            '' === $class ? '' : ' '.\htmlspecialchars($class, \ENT_QUOTES),
            $size,
            $size,
            $stroke,
            $this->drawing($name),
        );
    }

    private function drawing(string $name): string
    {
        if (isset($this->drawings[$name])) {
            return $this->drawings[$name];
        }

        $svg = \file_get_contents($this->directory.'/'.$name.'.svg');

        if (false === $svg || 1 !== \preg_match('#<svg[^>]*>(.*)</svg>#s', $svg, $inner)) {
            throw new \RuntimeException(\sprintf('Le dessin Lucide « %s » est introuvable.', $name));
        }

        return $this->drawings[$name] = \trim((string) \preg_replace('/\s+/', ' ', $inner[1]));
    }
}
