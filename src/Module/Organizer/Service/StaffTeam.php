<?php

declare(strict_types=1);

namespace App\Module\Organizer\Service;

use App\Module\Core\Domain\EmailAddress;
use App\Module\Core\Domain\StaffPassword;
use App\Module\Core\Domain\StaffRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\StaffMember;
use App\Module\Core\Entity\User;
use App\Module\Core\Repository\SessionRepository;
use App\Module\Core\Repository\StaffMemberRepository;
use App\Module\Organizer\Domain\Exception\InvalidSetup;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * L'équipe d'organisation d'une partie, à l'étape 5 de l'assistant (#174) :
 * on invite par e-mail, on change un rôle, on retire une invitation, et on
 * règle le mot de passe commissaire de ceux qui viennent sans compte
 * (ADR-049).
 */
final readonly class StaffTeam
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private StaffMemberRepository $staff,
        private SendLoginLink $links,
        private ClockInterface $clock,
        private SessionRepository $sessions,
    ) {
    }

    /**
     * @return list<StaffMember>
     */
    public function of(Event $event): array
    {
        return $this->staff->of($event);
    }

    /**
     * @throws InvalidSetup si l'adresse est déjà dans l'équipe, ou si trop d'invitations sont parties
     */
    public function invite(Event $event, User $inviter, EmailAddress $email, StaffRole $role, string $ip): void
    {
        if ($event->getOwner()?->getEmail()->value === $email->value) {
            throw new InvalidSetup('C\'est l\'adresse de l\'organisateur : il est commissaire de droit.');
        }

        foreach ($this->staff->of($event) as $member) {
            if ($member->getEmail()->value === $email->value) {
                throw new InvalidSetup(\sprintf('%s est déjà dans l\'équipe.', $email));
            }
        }

        $member = new StaffMember($event, $email, $role, $inviter, $this->clock->now());

        // L'e-mail d'abord : une invitation qui ne part pas ne s'enregistre pas.
        if (!$this->links->sendInvitation($member, $ip)) {
            throw new InvalidSetup('Trop d\'e-mails envoyés à cette adresse. Attends un quart d\'heure.');
        }

        $this->entityManager->persist($member);
        $this->entityManager->flush();
    }

    public function assign(Event $event, Uuid $memberId, StaffRole $role): void
    {
        $this->member($event, $memberId)?->assign($role);
        $this->entityManager->flush();
    }

    /**
     * L'invitation est retirée, et les desks qu'elle avait ouverts se
     * referment : un greffier retiré le jour J ne garde pas la main.
     */
    public function revoke(Event $event, Uuid $memberId): void
    {
        $member = $this->member($event, $memberId);

        if (null === $member) {
            return;
        }

        $member->revoke($this->clock->now());

        foreach ($this->sessions->promotedBy($member->getId()) as $session) {
            $session->demote();
        }

        $this->entityManager->flush();
    }

    /**
     * Le mot de passe commissaire de la partie (ADR-049) : celui que « Prendre
     * le desk » attend. Le changer retire le desk aux téléphones entrés avec.
     */
    public function changePassword(Event $event, StaffPassword $password): void
    {
        if ($password->value === $event->getStaffPassword()) {
            return;
        }

        $event->changeStaffPassword($password);

        // L'ancien mot de passe a pu fuiter : ceux qui sont entrés avec le
        // rendent. Le pont ne passe pas par lui, ses téléphones restent.
        foreach ($this->sessions->promotedByPasswordIn($event) as $session) {
            $session->demote();
        }

        $this->entityManager->flush();
    }

    private function member(Event $event, Uuid $memberId): ?StaffMember
    {
        foreach ($this->staff->of($event) as $member) {
            if ($member->getId()->equals($memberId)) {
                return $member;
            }
        }

        return null;
    }
}
