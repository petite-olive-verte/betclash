<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

use App\Module\Core\Domain\Exception\InvalidStaffPassword;

/**
 * Le mot de passe commissaire d'une partie (ADR-049), tel que l'organisateur
 * le dicte : en clair, et assez long pour que la salle ne le devine pas en
 * un week-end.
 */
final readonly class StaffPassword implements \Stringable
{
    public const int MIN_LENGTH = 8;

    /** La largeur de `core_event.staff_password`. */
    public const int MAX_LENGTH = 255;

    private function __construct(public string $value)
    {
    }

    /**
     * @throws InvalidStaffPassword si le mot de passe est trop court ou trop long
     */
    public static function fromString(string $raw): self
    {
        if (\mb_strlen($raw) < self::MIN_LENGTH) {
            throw new InvalidStaffPassword(\sprintf('Le mot de passe commissaire compte au moins %d caractères.', self::MIN_LENGTH));
        }

        if (\mb_strlen($raw) > self::MAX_LENGTH) {
            throw new InvalidStaffPassword('Ce mot de passe commissaire est trop long.');
        }

        return new self($raw);
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
