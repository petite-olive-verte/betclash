<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Organizer\Domain;

use App\Module\Organizer\Domain\EventDetails;
use App\Module\Organizer\Domain\Exception\InvalidSetup;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * L'étape 1 de l'assistant (#172) : un nom et des dates, le reste facultatif.
 */
final class EventDetailsTest extends TestCase
{
    #[TestDox('Le formulaire se lit dans le fuseau de la partie')]
    public function testTheFormIsReadInTheTimezoneOfTheGame(): void
    {
        $details = EventDetails::fromForm([
            'name' => '  Tournoi de Noël ',
            'subtitle' => '',
            'starts_at' => '2026-12-19T14:00',
            'ends_at' => '2026-12-19T23:00',
            'venue' => 'Le jardin de Malo',
        ], 'Europe/Paris');

        self::assertSame('Tournoi de Noël', $details->name);
        self::assertSame('', $details->subtitle);
        self::assertSame('2026-12-19T14:00:00+01:00', $details->startsAt->format(\DATE_ATOM));
        self::assertSame('Le jardin de Malo', $details->venue);
    }

    #[TestDox('Un évènement sans nom se refuse')]
    public function testAnEventWithoutANameIsRefused(): void
    {
        $this->expectException(InvalidSetup::class);
        $this->expectExceptionMessage('nom');

        EventDetails::fromForm(['name' => ' ', 'starts_at' => '2026-12-19T14:00', 'ends_at' => '2026-12-19T23:00'], 'Europe/Paris');
    }

    #[TestDox('Une fin avant le début se refuse')]
    public function testAnEndBeforeTheStartIsRefused(): void
    {
        $this->expectException(InvalidSetup::class);
        $this->expectExceptionMessage('fin');

        EventDetails::fromForm(['name' => 'Noël', 'starts_at' => '2026-12-19T14:00', 'ends_at' => '2026-12-18T23:00'], 'Europe/Paris');
    }

    #[TestDox('Une date illisible se refuse')]
    public function testAnUnreadableDateIsRefused(): void
    {
        $this->expectException(InvalidSetup::class);

        EventDetails::fromForm(['name' => 'Noël', 'starts_at' => 'demain', 'ends_at' => '2026-12-19T23:00'], 'Europe/Paris');
    }
}
