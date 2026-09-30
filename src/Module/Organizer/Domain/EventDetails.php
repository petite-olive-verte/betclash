<?php

declare(strict_types=1);

namespace App\Module\Organizer\Domain;

use App\Module\Organizer\Domain\Exception\InvalidSetup;

/**
 * L'étape 1 de l'assistant (#172) : le nom, le sous-titre (l'édition), les
 * dates et le lieu. Un nom et des dates suffisent ; l'évènement s'affiche
 * dans le design de BetClash, sans couleur ni police à lui.
 */
final readonly class EventDetails
{
    /** Les largeurs de `core_event`. */
    public const int NAME_MAX_LENGTH = 80;

    public const int SUBTITLE_MAX_LENGTH = 40;

    public const int VENUE_MAX_LENGTH = 80;

    /** Le format d'un `<input type="datetime-local">`. */
    public const string INPUT_FORMAT = 'Y-m-d\TH:i';

    private function __construct(
        public string $name,
        public string $subtitle,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public ?string $venue,
    ) {
    }

    /**
     * @param array<array-key, mixed> $form
     *
     * @throws InvalidSetup si le nom manque, si une date est illisible ou si la fin précède le début
     */
    public static function fromForm(array $form, string $timezone): self
    {
        $name = self::text($form, 'name');
        $subtitle = self::text($form, 'subtitle');
        $venue = self::text($form, 'venue');

        if ('' === $name) {
            throw new InvalidSetup('Donne un nom à l\'évènement.');
        }

        self::refuseLongerThan($name, self::NAME_MAX_LENGTH, 'Le nom');
        self::refuseLongerThan($subtitle, self::SUBTITLE_MAX_LENGTH, 'Le sous-titre');
        self::refuseLongerThan($venue, self::VENUE_MAX_LENGTH, 'Le lieu');

        $zone = new \DateTimeZone($timezone);
        $startsAt = self::date($form, 'starts_at', $zone, 'Le début');
        $endsAt = self::date($form, 'ends_at', $zone, 'La fin');

        if ($endsAt <= $startsAt) {
            throw new InvalidSetup('La fin vient après le début.');
        }

        return new self($name, $subtitle, $startsAt, $endsAt, '' === $venue ? null : $venue);
    }

    /**
     * @param array<array-key, mixed> $form
     */
    private static function text(array $form, string $key): string
    {
        $value = $form[$key] ?? '';

        return \is_scalar($value) ? \trim(\preg_replace('/\s+/u', ' ', (string) $value) ?? '') : '';
    }

    /**
     * @param array<array-key, mixed> $form
     */
    private static function date(array $form, string $key, \DateTimeZone $zone, string $what): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!'.self::INPUT_FORMAT, self::text($form, $key), $zone);

        return false === $date ? throw new InvalidSetup(\sprintf('%s ne se lit pas : choisis une date et une heure.', $what)) : $date;
    }

    private static function refuseLongerThan(string $value, int $max, string $what): void
    {
        if (\mb_strlen($value) > $max) {
            throw new InvalidSetup(\sprintf('%s fait au plus %d caractères.', $what, $max));
        }
    }
}
