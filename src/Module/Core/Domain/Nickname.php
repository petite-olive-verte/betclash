<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

use App\Module\Core\Domain\Exception\InvalidNickname;

/**
 * Le pseudo d'un participant : 2 à 24 caractères, unique dans l'évènement
 * (doc/05-flow-invitation.md §3). L'unicité se juge sur la « clé » — minuscules
 * sans accents — pour que « Bébé » et « bebe » ne soient qu'une seule personne.
 */
final readonly class Nickname implements \Stringable
{
    public const int MIN_LENGTH = 2;

    public const int MAX_LENGTH = 24;

    /**
     * Les mots que personne ne prend : ils désignent la maison ou le staff.
     *
     * @var list<string>
     */
    public const array RESERVED = ['maison', 'banque', 'betclash', 'commissaire', 'greffier', 'organisateur'];

    private function __construct(public string $value, public string $key)
    {
    }

    /**
     * @throws InvalidNickname si le pseudo est illisible, hors bornes ou réservé
     */
    public static function fromString(string $raw): self
    {
        $value = \trim(\preg_replace('/\s+/u', ' ', $raw) ?? $raw);
        $length = \mb_strlen($value);

        if ($length < self::MIN_LENGTH) {
            throw new InvalidNickname(\sprintf('Un pseudo fait au moins %d caractères.', self::MIN_LENGTH));
        }

        if ($length > self::MAX_LENGTH) {
            throw new InvalidNickname(\sprintf('Un pseudo fait au plus %d caractères.', self::MAX_LENGTH));
        }

        if (1 === \preg_match('/\p{Cc}/u', $value)) {
            throw new InvalidNickname('Ce pseudo contient des caractères illisibles.');
        }

        $key = self::normalize($value);

        if (\in_array($key, self::RESERVED, true)) {
            throw new InvalidNickname('Ce pseudo est réservé — prends-en un autre.');
        }

        return new self($value, $key);
    }

    /**
     * Minuscules, accents retirés : deux pseudos qui donnent la même clé sont
     * le même pseudo.
     */
    public static function normalize(string $value): string
    {
        $lower = \mb_strtolower($value);
        $decomposed = \Normalizer::normalize($lower, \Normalizer::FORM_D);

        if (!\is_string($decomposed)) {
            return $lower;
        }

        $stripped = \preg_replace('/\p{Mn}+/u', '', $decomposed) ?? $decomposed;
        $recomposed = \Normalizer::normalize($stripped, \Normalizer::FORM_C);

        return \is_string($recomposed) ? $recomposed : $stripped;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
