<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Core\Entity;

use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Domain\PhaseStatus;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Tests\Support\UsesTheEditionRules;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le programme d'une partie : une phase active à la fois, strictement
 * séquentielle (doc/03-flow-partie.md §2).
 *
 * Rien ici ne touche la base : ce sont les gardes du domaine, celles que le
 * desk du commissaire s'appuie dessus pour refuser un geste impossible.
 */
final class PhaseTest extends TestCase
{
    use UsesTheEditionRules;

    #[TestDox('Une phase naît en attente')]
    public function testAPhaseIsBornPending(): void
    {
        self::assertSame(PhaseStatus::Pending, $this->phase()->getStatus());
    }

    #[TestDox('Une phase en attente s\'active, et une phase active se ferme')]
    public function testAPendingPhaseActivatesAndAnActivePhaseCloses(): void
    {
        $phase = $this->phase();

        $phase->activate();
        self::assertSame(PhaseStatus::Active, $phase->getStatus());

        $phase->close();
        self::assertSame(PhaseStatus::Closed, $phase->getStatus());
    }

    #[TestDox('Une phase fermée ne se rouvre pas')]
    public function testAClosedPhaseDoesNotReopen(): void
    {
        $phase = $this->phase();
        $phase->activate();
        $phase->close();

        $this->expectExceptionMessage('ne passe pas « active »');

        $phase->activate();
    }

    #[TestDox('Une phase en attente ne se ferme pas sans avoir été active')]
    public function testAPendingPhaseDoesNotCloseWithoutHavingBeenActive(): void
    {
        $this->expectExceptionMessage('ne passe pas « closed »');

        $this->phase()->close();
    }

    #[TestDox('Une partie se lance quand elle a deux participants et un programme')]
    public function testAnEventStartsWhenItHasTwoParticipantsAndAProgramme(): void
    {
        $event = $this->openedEvent();
        new Phase($event, 1, PhaseKind::Duels, 'Samedi — duels');
        $this->joins($event, 2);

        $event->start();

        self::assertSame(EventStatus::Running, $event->getStatus());
    }

    #[TestDox('Une partie sans programme ne se lance pas')]
    public function testAnEventWithoutAProgrammeDoesNotStart(): void
    {
        $event = $this->openedEvent();
        $this->joins($event, 2);

        $this->expectExceptionMessage('aucune phase');

        $event->start();
    }

    #[TestDox('Une partie à un seul participant ne se lance pas')]
    public function testAnEventWithASingleParticipantDoesNotStart(): void
    {
        $event = $this->openedEvent();
        new Phase($event, 1, PhaseKind::Duels, 'Samedi — duels');
        $this->joins($event, 1);

        $this->expectExceptionMessage('deux participants');

        $event->start();
    }

    #[TestDox('Une partie déjà lancée ne se relance pas')]
    public function testAnAlreadyStartedEventDoesNotStartAgain(): void
    {
        $event = $this->openedEvent();
        new Phase($event, 1, PhaseKind::Duels, 'Samedi — duels');
        $this->joins($event, 2);
        $event->start();

        $this->expectExceptionMessage('ne se lance pas');

        $event->start();
    }

    private function phase(): Phase
    {
        return new Phase($this->openedEvent(), 1, PhaseKind::Duels, 'Samedi — duels');
    }

    private function openedEvent(): Event
    {
        $event = new Event(
            'Olympiade de l\'adresse',
            'Édition 2',
            'olympiade-2',
            'Europe/Paris',
            new \DateTimeImmutable('2026-10-10 10:00:00'),
            null,
            JoinCode::fromString('ABC234'),
            self::theEditionRules(),
        );
        $event->open();

        return $event;
    }

    private function joins(Event $event, int $count): void
    {
        for ($i = 0; $i < $count; ++$i) {
            new Participant(
                $event,
                Nickname::fromString('Joueur '.($i + 1)),
                'renard',
                ParticipantRole::Player,
            );
        }
    }
}
