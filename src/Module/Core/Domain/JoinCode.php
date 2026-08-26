<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

use App\Module\Core\Domain\Exception\InvalidJoinCode;

/**
 * Le code de partie : six caractères d'un alphabet sans ambiguïté, ni 0/O ni
 * 1/I (doc/05-flow-invitation.md §2). La saisie est tolérante — casse, espaces
 * et tirets sont absorbés —, la valeur stockée ne l'est pas.
 */
final readonly class JoinCode implements \Stringable
{
    public const string ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public const int LENGTH = 6;

    private function __construct(public string $value)
    {
    }

    public static function random(): self
    {
        $code = '';
        for ($i = 0; $i < self::LENGTH; ++$i) {
            $code .= self::ALPHABET[\random_int(0, \strlen(self::ALPHABET) - 1)];
        }

        return new self($code);
    }

    /**
     * @throws InvalidJoinCode si, une fois normalisé, le code n'est pas lisible
     */
    public static function fromString(string $raw): self
    {
        $code = \strtoupper(\str_replace([' ', '-', '_'], '', \trim($raw)));

        if (self::LENGTH !== \strlen($code)) {
            throw new InvalidJoinCode(\sprintf('Un code de partie fait %d caractères, « %s » en fait %d.', self::LENGTH, $raw, \strlen($code)));
        }

        if (\strlen($code) !== \strspn($code, self::ALPHABET)) {
            throw new InvalidJoinCode(\sprintf('Le code « %s » emploie des caractères hors de l\'alphabet %s.', $raw, self::ALPHABET));
        }

        return new self($code);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
