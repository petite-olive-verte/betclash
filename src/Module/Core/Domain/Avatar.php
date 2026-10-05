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
     * Les avatars qu'on ne peut plus prendre : ceux que d'autres portent déjà.
     * Chacun a le sien tant qu'il en reste ; une partie plus nombreuse que le
     * jeu d'avatars les partage à nouveau, plutôt que de fermer sa porte.
     *
     * @param list<string> $worn les avatars des autres participants
     *
     * @return list<string>
     */
    public static function unavailable(array $worn): array
    {
        $taken = \array_values(\array_intersect(self::keys(), $worn));

        return \count($taken) === \count(self::GLYPHS) ? [] : $taken;
    }

    /**
     * Le premier avatar encore libre, celui que l'entrée propose d'office.
     *
     * @param list<string> $worn
     */
    public static function firstFree(array $worn): string
    {
        return \array_values(\array_diff(self::keys(), self::unavailable($worn)))[0];
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return \array_keys(self::GLYPHS);
    }
}
