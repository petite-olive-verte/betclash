<?php

declare(strict_types=1);

namespace App\Module\Organizer\Service;

use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\User;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Organizer\Domain\EventDates;
use App\Module\Titles\Contract\CeremonyReaderInterface;

/**
 * Les cartes de « Mes évènements » (#170).
 */
final readonly class MyEvents
{
    public function __construct(
        private EventRepository $events,
        private ParticipantRepository $participants,
        private CeremonyReaderInterface $ceremony,
    ) {
    }

    /**
     * @return list<EventCard>
     */
    public function of(User $owner): array
    {
        return \array_map($this->card(...), $this->events->ownedBy($owner));
    }

    private function card(Event $event): EventCard
    {
        $players = self::players(\count($this->participants->players($event)));
        $dates = EventDates::describe($event->getStartsAt(), $event->getEndsAt(), $event->getTimezone());

        [$state, $tone, $meta, $action] = match (true) {
            EventStatus::Draft === $event->getStatus() => ['Brouillon', EventCard::TONE_DRAFT, 'À terminer', 'Reprendre'],
            $event->isOver() => ['Terminé', EventCard::TONE_OVER, $players.$this->champion($event), 'Voir les résultats'],
            $event->isRunning() => ['En cours', EventCard::TONE_RUNNING, $players.' · '.($event->getActivePhase()?->getLabel() ?? 'entre deux phases'), 'Gérer'],
            default => ['Lobby ouvert', EventCard::TONE_OPEN, $players.' · lobby ouvert', 'Gérer'],
        };

        return new EventCard($event->getJoinCode()->value, $event->getName(), $state, $tone, $dates, $meta, $action);
    }

    /**
     * « · champion : Alice », une fois le titre **révélé** : le nommer avant
     * gâcherait la cérémonie à qui ouvre la page pendant qu'elle se joue.
     */
    private function champion(Event $event): string
    {
        foreach ($this->ceremony->titles($event) as $title) {
            if ('absolute_champion' === $title->key && $title->revealed && null !== $title->winner()) {
                return ' · champion : '.$title->winner()->name;
            }
        }

        return '';
    }

    private static function players(int $count): string
    {
        return 1 === $count ? '1 joueur' : \sprintf('%d joueurs', $count);
    }
}
