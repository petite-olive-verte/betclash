<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Core\Entity;

use App\Module\Core\Domain\DeskDay;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\Exception\InvalidRestart;
use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Domain\MasterView;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Tests\Support\UsesTheEditionRules;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Ce que le domaine d'une partie sait de sa relance (#147).
 *
 * Rien ici ne touche la base : ce sont les gardes que le desk s'appuie dessus
 * pour refuser un geste impossible, et l'échange de code de partie qui fait
 * que les téléphones gardent leur adresse.
 */
final class EventTest extends TestCase
{
    use UsesTheEditionRules;

    #[TestDox('Une partie ouverte ou lancée s\'archive au profit de sa relance')]
    public function testAnOpenOrRunningEventStepsAsideForItsRestart(): void
    {
        foreach ([EventStatus::Open, EventStatus::Running] as $status) {
            $event = $this->openedEvent();

            if (EventStatus::Running === $status) {
                new Phase($event, 1, PhaseKind::Duels, 'Samedi — duels');
                $this->joins($event, 2);
                $event->start();
            }

            $event->stepAside(JoinCode::fromString('ZZZZZZ'), 'olympiade-r1');

            self::assertSame(EventStatus::Archived, $event->getStatus());
            self::assertSame('ZZZZZZ', $event->getJoinCode()->value);
            self::assertSame('olympiade-r1', $event->getSlug());
        }
    }

    #[TestDox('Une partie en préparation ne s\'archive pas : il n\'y a rien à relancer')]
    public function testADraftEventDoesNotStepAside(): void
    {
        $this->expectException(InvalidRestart::class);

        $this->draftEvent()->stepAside(JoinCode::fromString('ZZZZZZ'), 'olympiade-r1');
    }

    #[TestDox('Une partie terminée ne se relance pas non plus')]
    public function testAFinishedEventIsNotRestartedEither(): void
    {
        // Rien ne rend une partie `finished` aujourd'hui — `ChangePhase` refuse
        // de fermer la dernière phase —, mais la garde le nomme, et une garde
        // qu'aucun test ne tient tomberait au premier chemin qui y mène.
        $event = $this->openedEvent();
        (new \ReflectionProperty(Event::class, 'status'))->setValue($event, EventStatus::Finished);

        $this->expectException(InvalidRestart::class);

        $event->stepAside(JoinCode::fromString('ZZZZZZ'), 'olympiade-r1');
    }

    #[TestDox('Une partie déjà archivée ne s\'archive pas une seconde fois')]
    public function testAnArchivedEventDoesNotStepAsideTwice(): void
    {
        $event = $this->openedEvent();
        $event->stepAside(JoinCode::fromString('ZZZZZZ'), 'olympiade-r1');

        $this->expectException(InvalidRestart::class);

        $event->stepAside(JoinCode::fromString('YYYYYY'), 'olympiade-r2');
    }

    #[TestDox('La relance naît ouverte, le mur au lobby, et elle nomme la partie qu\'elle remplace')]
    public function testTheRestartIsBornOpenOnTheLobbyAndNamesWhatItReplaces(): void
    {
        $previous = $this->openedEvent();
        $previous->stepAside(JoinCode::fromString('ZZZZZZ'), 'olympiade-r1');

        $restart = $this->openedEvent();
        $restart->restarts($previous);

        self::assertSame(EventStatus::Open, $restart->getStatus());
        self::assertTrue($restart->projects(MasterView::Lobby));
        self::assertSame($previous, $restart->getRestartedFrom());
    }

    #[TestDox('La lignée remonte les parties archivées, de la plus récente à la plus ancienne')]
    public function testTheLineageWalksBackThroughTheArchivedEvents(): void
    {
        $first = $this->openedEvent();
        $second = $this->openedEvent();
        $third = $this->openedEvent();

        $second->restarts($first);
        $third->restarts($second);

        self::assertSame([], $first->lineage());
        self::assertSame([$first], $second->lineage());
        self::assertSame([$second, $first], $third->lineage());
    }

    #[TestDox('Le jour du commissaire : avant le lancement, puis samedi, puis dimanche dès que la phase des équipes est atteinte, et le reste jusqu\'au bout')]
    public function testTheCommissionerDayFollowsTheReachedPhases(): void
    {
        $event = $this->draftEvent();
        $duels = new Phase($event, 1, PhaseKind::Duels, 'Samedi — duels');
        $teams = new Phase($event, 2, PhaseKind::TeamMatches, 'Dimanche — matchs');
        $vote = new Phase($event, 3, PhaseKind::Vote, 'Dimanche soir — vote');

        self::assertSame(DeskDay::BeforeLaunch, $event->deskDay());

        $event->open();
        $this->joins($event, 2);

        self::assertSame(DeskDay::BeforeLaunch, $event->deskDay());

        $event->start();

        self::assertSame(DeskDay::Saturday, $event->deskDay());
        self::assertFalse($event->hasReachedTheVote());

        $duels->close();
        $teams->activate();

        self::assertSame(DeskDay::Sunday, $event->deskDay());

        // Pendant le vote, la phase des équipes est close : c'est toujours
        // dimanche.
        $teams->close();
        $vote->activate();

        self::assertSame(DeskDay::Sunday, $event->deskDay());
        self::assertTrue($event->hasReachedTheVote());
    }

    #[TestDox('Un programme sans phase des équipes reste au samedi, et atteint quand même le vote')]
    public function testAProgramWithoutTeamsStaysOnSaturday(): void
    {
        $event = $this->openedEvent();
        $duels = new Phase($event, 1, PhaseKind::Duels, 'Samedi — duels');
        $ceremony = new Phase($event, 2, PhaseKind::Ceremony, 'Remise des prix');
        $this->joins($event, 2);
        $event->start();
        $duels->close();
        $ceremony->activate();

        self::assertSame(DeskDay::Saturday, $event->deskDay());
        self::assertTrue($event->hasReachedTheVote());
    }

    private function openedEvent(): Event
    {
        $event = $this->draftEvent();
        $event->open();

        return $event;
    }

    private function draftEvent(): Event
    {
        return new Event(
            'Olympiade de l\'adresse',
            '2',
            'olympiade',
            'Europe/Paris',
            new \DateTimeImmutable('2026-10-10 10:00:00'),
            null,
            JoinCode::fromString('ABCDEF'),
            self::theEditionRules(),
        );
    }

    private function joins(Event $event, int $count): void
    {
        for ($i = 0; $i < $count; ++$i) {
            new Participant(
                $event,
                Nickname::fromString('Joueur '.($i + 1)),
                'hibou',
                ParticipantRole::Player,
            );
        }
    }
}
