<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Core\Domain;

use App\Module\Core\Domain\Daylight;
use App\Module\Core\Domain\Theme;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Les heures claires de la partie (#139). Deux bornes, un fuseau, et une
 * réponse qui ne dépend ni de l'appareil qui regarde ni de l'heure du soleil :
 * toute la salle bascule au même moment.
 */
final class DaylightTest extends TestCase
{
    private const string PARIS = 'Europe/Paris';

    #[DataProvider('momentsOfTheDay')]
    #[TestDox('Le mode se lit à l\'heure de la partie')]
    public function testTheModeIsReadAtTheTimeOfTheEvent(string $instant, Theme $expected): void
    {
        self::assertSame($expected, $this->daylight()->theme(new \DateTimeImmutable($instant)));
    }

    /**
     * @return iterable<string, array{string, Theme}>
     */
    public static function momentsOfTheDay(): iterable
    {
        // Les instants sont écrits en UTC exprès : c'est le fuseau de la
        // partie qui doit trancher, pas celui du serveur.
        yield 'sept heures du matin à Paris' => ['2026-10-10T05:00:00+00:00', Theme::Dark];
        yield 'la borne du matin, pile' => ['2026-10-10T06:00:00+00:00', Theme::Light];
        yield 'deux heures de l\'après-midi' => ['2026-10-10T12:00:00+00:00', Theme::Light];
        yield 'une minute avant la borne du soir' => ['2026-10-10T16:59:00+00:00', Theme::Light];
        yield 'la borne du soir, pile' => ['2026-10-10T17:00:00+00:00', Theme::Dark];
        yield 'la cérémonie du dimanche soir' => ['2026-10-11T18:30:00+00:00', Theme::Dark];
        yield 'minuit' => ['2026-10-10T22:00:00+00:00', Theme::Dark];
    }

    #[TestDox('Une heure de serveur qui ressemble au jour ne suffit pas')]
    public function testAServerHourThatLooksLikeDayIsNotEnough(): void
    {
        // Le même instant : 21 h à Tokyo, 14 h à Paris. La salle est à Paris.
        $tokyo = new Daylight('08:00', '19:00', new \DateTimeZone('Asia/Tokyo'));

        $instant = new \DateTimeImmutable('2026-10-10T12:00:00+00:00');

        self::assertSame(Theme::Dark, $tokyo->theme($instant));
        self::assertSame(Theme::Light, $this->daylight()->theme($instant));
    }

    #[TestDox('Les prochaines bascules viennent dans l\'ordre, avec ce qu\'elles amènent')]
    public function testTheNextSwitchoversComeInOrderWithWhatTheyBring(): void
    {
        // Samedi, deux heures de l'après-midi à Paris.
        $switches = $this->daylight()->switches(new \DateTimeImmutable('2026-10-10T12:00:00+00:00'), 3);

        self::assertSame(
            [
                ['2026-10-10T19:00:00+02:00', Theme::Dark],
                ['2026-10-11T08:00:00+02:00', Theme::Light],
                ['2026-10-11T19:00:00+02:00', Theme::Dark],
            ],
            \array_map(
                static fn ($switch): array => [$switch->at->format(\DATE_ATOM), $switch->brings],
                $switches,
            ),
        );
    }

    #[TestDox('Une bascule déjà atteinte n\'est plus à venir')]
    public function testASwitchoverAlreadyReachedIsNoLongerToCome(): void
    {
        $switches = $this->daylight()->switches(new \DateTimeImmutable('2026-10-10T17:00:00+00:00'), 1);

        self::assertSame('2026-10-11T08:00:00+02:00', $switches[0]->at->format(\DATE_ATOM));
        self::assertSame(Theme::Light, $switches[0]->brings);
    }

    #[TestDox('Le changement d\'heure ne déplace pas la borne locale')]
    public function testTheClockChangeDoesNotMoveTheLocalBound(): void
    {
        // La France repasse à l'heure d'hiver dans la nuit du 24 au 25 octobre
        // 2026 : la borne du matin reste 8 h à la pendule de la salle.
        $switches = $this->daylight()->switches(new \DateTimeImmutable('2026-10-24T20:00:00+00:00'), 1);

        self::assertSame('2026-10-25T08:00:00+01:00', $switches[0]->at->format(\DATE_ATOM));
    }

    private function daylight(): Daylight
    {
        return new Daylight('08:00', '19:00', new \DateTimeZone(self::PARIS));
    }
}
