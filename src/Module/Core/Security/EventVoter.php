<?php

declare(strict_types=1);

namespace App\Module\Core\Security;

use App\Module\Core\Entity\Event;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Les deux droits du MVP, toujours relatifs à un évènement
 * (doc/04-flow-utilisateurs.md §2) :
 *
 * - `participant` : cette session appartient à quelqu'un de cette partie ;
 * - `staff` : ce téléphone est celui du greffier ou du commissaire.
 *
 * @extends Voter<string, Event>
 */
final class EventVoter extends Voter
{
    public const string PARTICIPANT = 'participant';

    public const string STAFF = 'staff';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return \in_array($attribute, [self::PARTICIPANT, self::STAFF], true) && $subject instanceof Event;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        $identity = $token->getUser();

        if (!$identity instanceof ParticipantIdentity) {
            return false;
        }

        if (!$identity->eventId->equals($subject->getId())) {
            return false;
        }

        return match ($attribute) {
            self::PARTICIPANT => true,
            self::STAFF => $identity->staff,
            default => false,
        };
    }
}
