<?php

declare(strict_types=1);

namespace App\Module\Organizer\Service;

use App\Module\Core\Domain\Exception\InvalidJoinCode;
use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\StaffMember;
use App\Module\Core\Entity\User;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\StaffMemberRepository;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Qui touche à quelle partie, côté organisateur (#174). Le propriétaire
 * règle tout ; un membre de l'équipe voit la fiche et prend le desk. Une
 * partie qu'on ne tient pas n'existe pas, vue d'ici : elle répond comme un
 * code inconnu.
 */
final readonly class EventAccess
{
    public function __construct(
        private EventRepository $events,
        private StaffMemberRepository $staff,
    ) {
    }

    /** La partie de ce code, si ce compte en est le propriétaire. */
    public function owned(string $code, User $user): Event
    {
        $event = $this->find($code);

        return null !== $event && $event->isOwnedBy($user) ? $event : throw self::unknown();
    }

    /** La partie de ce code, si ce compte en est le propriétaire ou un membre de l'équipe. */
    public function managed(string $code, User $user): Event
    {
        $event = $this->find($code);

        return null !== $event && $this->manages($event, $user) ? $event : throw self::unknown();
    }

    /** L'invitation par laquelle ce compte tient la partie ; `null` pour le propriétaire. */
    public function membershipOf(Event $event, User $user): ?StaffMember
    {
        return $this->staff->heldIn($event, $user);
    }

    private function manages(Event $event, User $user): bool
    {
        return $event->isOwnedBy($user) || null !== $this->staff->heldIn($event, $user);
    }

    private function find(string $code): ?Event
    {
        try {
            return $this->events->findOneByJoinCode(JoinCode::fromString($code));
        } catch (InvalidJoinCode) {
            return null;
        }
    }

    private static function unknown(): NotFoundHttpException
    {
        return new NotFoundHttpException('Aucune de tes parties ne porte ce code.');
    }
}
