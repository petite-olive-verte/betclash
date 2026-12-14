<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Core\Entity\Participant;
use App\Module\Teams\Domain\Exception\InvalidTeamMatch;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamBattle;
use App\Module\Teams\Event\TeamBattleSettled;
use App\Module\Teams\Repository\TeamMemberRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Le geste du desk qui règle une bataille (#278) : le dernier joueur debout,
 * et son équipe gagne. Un joueur sans équipe ne peut pas l'être.
 *
 * Le verdict part après le commit (doc/01-architecture.md §4.2) : classement,
 * prime de l'équipe, mur.
 */
final readonly class DesignateSurvivor
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TeamMemberRepository $members,
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * L'équipe que le survivant ferait gagner : celle du joueur à cet instant.
     *
     * @throws InvalidTeamMatch un joueur hors équipe
     */
    public function teamOf(TeamBattle $battle, Participant $survivor): Team
    {
        $team = $this->members->of($battle->getEvent(), $survivor)?->getTeam();

        if (null === $team) {
            throw new InvalidTeamMatch(\sprintf('%s n\'est dans aucune équipe : le survivant fait gagner la sienne.', $survivor->getNickname()));
        }

        return $team;
    }

    /**
     * `$expected` est l'équipe que l'écran du verdict a annoncée : si le joueur
     * a changé d'équipe depuis, rien ne s'écrit.
     *
     * @throws InvalidTeamMatch un joueur hors équipe ou passé dans une autre, une bataille déjà réglée
     */
    public function __invoke(TeamBattle $battle, Participant $survivor, ?Uuid $expected = null): TeamBattle
    {
        $team = $this->teamOf($battle, $survivor);

        if (null !== $expected && !$team->getId()->equals($expected)) {
            throw new InvalidTeamMatch(\sprintf('%s a changé d\'équipe depuis l\'écran du verdict : vérifie avant de confirmer.', $survivor->getNickname()));
        }

        $this->entityManager->wrapInTransaction(static function (EntityManagerInterface $entityManager) use ($battle, $survivor, $team): void {
            $battle->designate($survivor, $team);
            $entityManager->flush();
        });

        $this->bus->dispatch(new TeamBattleSettled(
            $battle->getId(),
            $battle->getEvent()->getId(),
            $survivor->getId(),
            $survivor->getNickname(),
            $team->getId(),
            $team->getName(),
        ));

        return $battle;
    }
}
