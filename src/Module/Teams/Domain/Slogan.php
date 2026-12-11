<?php

declare(strict_types=1);

namespace App\Module\Teams\Domain;

use App\Module\Teams\Domain\Exception\InvalidTeam;

/**
 * Le slogan d'une équipe, nettoyé et vérifié (#279) : les espaces resserrés,
 * de 1 à 140 caractères.
 */
final readonly class Slogan
{
    public const int MAX_LENGTH = 140;

    private function __construct(public string $value)
    {
    }

    /**
     * @throws InvalidTeam un texte vide ou trop long
     */
    public static function from(string $typed): self
    {
        $slogan = \trim((string) \preg_replace('/\s+/u', ' ', $typed));

        if ('' === $slogan) {
            throw new InvalidTeam('Écris un slogan.');
        }

        if (\mb_strlen($slogan) > self::MAX_LENGTH) {
            throw new InvalidTeam(\sprintf('Un slogan tient en %d caractères au plus.', self::MAX_LENGTH));
        }

        return new self($slogan);
    }
}
