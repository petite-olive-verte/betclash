<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

/**
 * Les vingt-quatre avatars proposés à l'entrée. Ce sont des emoji natifs, pas
 * une police d'icônes ni un téléversement (doc/15-maquettes.md §3). La base
 * stocke la clé, l'écran affiche le glyphe.
 */
final class Avatar
{
    /** @var array<string, string> */
    public const array GLYPHS = [
        'renard' => '🦊',
        'panda' => '🐼',
        'hibou' => '🦉',
        'poulpe' => '🐙',
        'lion' => '🦁',
        'abeille' => '🐝',
        'crabe' => '🦀',
        'tortue' => '🐢',
        'licorne' => '🦄',
        'manchot' => '🐧',
        'herisson' => '🦔',
        'baleine' => '🐳',
        'dinosaure' => '🦖',
        'grenouille' => '🐸',
        'aigle' => '🦅',
        'loup' => '🐺',
        'blaireau' => '🦡',
        'koala' => '🐨',
        'flamant' => '🦩',
        'cheval' => '🐴',
        'cerf' => '🦌',
        'coccinelle' => '🐞',
        'dauphin' => '🐬',
        'canard' => '🦆',
    ];

    public static function exists(string $key): bool
    {
        return \array_key_exists($key, self::GLYPHS);
    }

    public static function glyph(string $key): string
    {
        return self::GLYPHS[$key] ?? '🎲';
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return \array_keys(self::GLYPHS);
    }
}
