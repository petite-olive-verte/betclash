<?php

declare(strict_types=1);

namespace App\Module\Teams\Repository;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Teams\Entity\TeamMember;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TeamMember>
 */
final class TeamMemberRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TeamMember::class);
    }

    /**
     * L'appartenance d'un joueur, s'il en a une. « Un joueur, une équipe » :
     * la contrainte `uniq_team_member_participant` garantit qu'il n'y en a
     * jamais deux à trouver.
     */
    public function of(Event $event, Participant $participant): ?TeamMember
    {
        return $this->findOneBy(['event' => $event, 'participant' => $participant]);
    }

    /**
     * Les membres d'une édition, groupés par identifiant d'équipe.
     *
     * C'est ce que lit le mur : `Team` ne porte pas de collection, qui se
     * périmerait entre une affectation et la repeinte qui la suit.
     *
     * @return array<string, list<TeamMember>>
     */
    public function byTeam(Event $event): array
    {
        $grouped = [];

        foreach ($this->ofEvent($event) as $member) {
            $grouped[$member->getTeamId()][] = $member;
        }

        return $grouped;
    }

    /**
     * Toutes les appartenances d'une édition, indexées par identifiant de
     * participant : le desk affiche vingt-cinq lignes, et les interroger une à
     * une ferait vingt-cinq requêtes.
     *
     * @return array<string, TeamMember>
     */
    public function byParticipant(Event $event): array
    {
        $indexed = [];

        foreach ($this->ofEvent($event) as $member) {
            $indexed[$member->getParticipant()->getId()->toRfc4122()] = $member;
        }

        return $indexed;
    }

    /**
     * @return list<TeamMember>
     */
    private function ofEvent(Event $event): array
    {
        /** @var list<TeamMember> $members */
        $members = $this->createQueryBuilder('m')
            ->andWhere('m.event = :event')
            ->setParameter('event', $event)
            ->getQuery()
            ->getResult();

        return $members;
    }
}
