<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Organizer\Domain;

use App\Module\Core\Domain\PhaseKind;
use App\Module\Organizer\Domain\Exception\InvalidSetup;
use App\Module\Organizer\Domain\PhasePlan;
use App\Module\Organizer\Domain\Programme;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le programme que l'organisateur empile à l'étape 2 de l'assistant (#172) :
 * des phases dans l'ordre, la cérémonie toujours en dernier.
 */
final class ProgrammeTest extends TestCase
{
    #[TestDox("Un évènement neuf reçoit le programme de l'Olympiade, calé sur ses dates")]
    public function testANewEventGetsTheOlympiadeProgrammeFittedToItsDates(): void
    {
        $programme = Programme::byDefault(new \DateTimeImmutable('2026-12-19 10:00'), new \DateTimeImmutable('2026-12-20 19:00'));

        self::assertSame(
            [PhaseKind::Duels, PhaseKind::Draft, PhaseKind::TeamMatches, PhaseKind::Vote, PhaseKind::Ceremony],
            $programme->kinds(),
        );
        self::assertEquals(new \DateTimeImmutable('2026-12-19 10:00'), $programme->phases[0]->startsAt);
        self::assertEquals(new \DateTimeImmutable('2026-12-20 18:00'), $programme->phases[4]->startsAt);
    }

    #[TestDox('Une phase ajoutée se glisse avant la cérémonie')]
    public function testAnAddedPhaseSlipsInBeforeTheCeremony(): void
    {
        $programme = $this->short()->add(PhaseKind::Vote);

        self::assertSame([PhaseKind::Duels, PhaseKind::Vote, PhaseKind::Ceremony], $programme->kinds());
    }

    #[TestDox('Une phase monte et descend, sans jamais passer la cérémonie')]
    public function testAPhaseMovesUpAndDownWithoutEverPassingTheCeremony(): void
    {
        $programme = $this->short()->add(PhaseKind::Vote)->moveUp(1);
        self::assertSame([PhaseKind::Vote, PhaseKind::Duels, PhaseKind::Ceremony], $programme->kinds());

        $programme = $programme->moveDown(1);
        self::assertSame([PhaseKind::Vote, PhaseKind::Duels, PhaseKind::Ceremony], $programme->kinds());
    }

    #[TestDox('Une phase glissée prend le rang demandé, sans jamais passer la cérémonie')]
    public function testADraggedPhaseTakesTheRequestedRankWithoutEverPassingTheCeremony(): void
    {
        $programme = $this->short()->add(PhaseKind::Draft)->add(PhaseKind::Vote);

        self::assertSame(
            [PhaseKind::Vote, PhaseKind::Duels, PhaseKind::Draft, PhaseKind::Ceremony],
            $programme->apply('move:2:0', '')->kinds(),
        );
        self::assertSame(
            [PhaseKind::Draft, PhaseKind::Vote, PhaseKind::Duels, PhaseKind::Ceremony],
            $programme->apply('move:0:9', '')->kinds(),
        );
    }

    #[TestDox('La cérémonie ne se glisse pas ailleurs')]
    public function testTheCeremonyCannotBeDragged(): void
    {
        $this->expectException(InvalidSetup::class);

        $this->short()->add(PhaseKind::Vote)->apply('move:2:0', '');
    }

    #[TestDox('La cérémonie ne se retire pas, les autres phases si')]
    public function testTheCeremonyCannotBeRemovedTheOthersCan(): void
    {
        $programme = $this->short()->add(PhaseKind::Vote)->remove(0);
        self::assertSame([PhaseKind::Vote, PhaseKind::Ceremony], $programme->kinds());

        $this->expectException(InvalidSetup::class);
        $programme->remove(1);
    }

    #[TestDox('Un programme sans autre phase que la cérémonie se refuse')]
    public function testAProgrammeWithNothingButTheCeremonyIsRefused(): void
    {
        $this->expectException(InvalidSetup::class);

        new Programme([new PhasePlan(PhaseKind::Ceremony, 'Remise des prix', null)]);
    }

    #[TestDox('Une phase sans libellé se refuse')]
    public function testAPhaseWithoutALabelIsRefused(): void
    {
        $this->expectException(InvalidSetup::class);

        new PhasePlan(PhaseKind::Duels, '  ', null);
    }

    private function short(): Programme
    {
        return new Programme([
            new PhasePlan(PhaseKind::Duels, 'Les duels', null),
            new PhasePlan(PhaseKind::Ceremony, 'Remise des prix', null),
        ]);
    }
}
