<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

use App\Module\Core\Domain\Exception\InvalidEmailAddress;

/**
 * L'adresse d'un compte (#169), en minuscules et sans espaces autour : c'est
 * elle qui identifie l'organisateur, et « Camille@Exemple.fr » et
 * « camille@exemple.fr » sont la même boîte.
 */
final readonly class EmailAddress implements \Stringable
{
    /** La largeur de `core_user.email`. */
    public const int MAX_LENGTH = 180;

    private function __construct(public string $value)
    {
    }

    /**
     * @throws InvalidEmailAddress si l'adresse est illisible ou trop longue
     */
    public static function fromString(string $raw): self
    {
        $value = \mb_strtolower(\trim($raw));

        if (false === \filter_var($value, \FILTER_VALIDATE_EMAIL)) {
            throw new InvalidEmailAddress('Cette adresse e-mail ne semble pas valide.');
        }

        if (\mb_strlen($value) > self::MAX_LENGTH) {
            throw new InvalidEmailAddress('Cette adresse e-mail est trop longue.');
        }

        return new self($value);
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
