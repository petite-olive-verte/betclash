<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Domain\ParticipantStatus;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Teams\Domain\Exception\InvalidSloganVote;
use App\Module\Teams\Domain\SloganBallot;
use App\Module\Teams\Entity\SloganVote;
use App\Module\Teams\Event\SloganVoteCast;
use App\Module\Teams\Repository\SloganVoteRepository;
use App\Module\Teams\Repository\TeamMemberRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Déposer son bulletin du vote du slogan (#280, ADR-061) : les slogans des
 * autres équipes, classés 3 · 2 · 1. Le bulletin remplace le précédent tant
 * que la phase est ouverte.
 *
 * Les joueurs votent, pas les spectateurs : c'est la salle des équipes qui
 * élit son slogan, et le mur compte « N votes sur M joueurs ».
 */
final readonly class CastSloganVote
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private SloganVoteBox $box,
        private SloganVoteRepository $votes,
        private TeamMemberRepository $members,
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * @param array<int, string> $teamIds les équipes par emplacement, du meilleur slogan au troisième
     *
     * @throws InvalidSloganVote scrutin fermé, votant retiré ou spectateur, son équipe, bulletin incomplet
     */
    public function __invoke(Event $event, Participant $voter, array $teamIds): void
    {
        $phase = $this->box->phaseOf($event);

        if (!$phase instanceof Phase) {
            throw new InvalidSloganVote('Cette partie n\'a pas de vote du slogan.');
        }

        if (ParticipantRole::Player !== $voter->getRole()) {
            throw new InvalidSloganVote('Le vote du slogan est celui des joueurs.');
        }

        $own = $this->members->of($event, $voter)?->getTeam();

        if (null !== $own && \in_array($own->getId()->toRfc4122(), $teamIds, true)) {
            throw new InvalidSloganVote('Tu ne votes pas pour le slogan de ton équipe : classe ceux des autres.');
        }

        $this->entityManager->wrapInTransaction(function (EntityManagerInterface $entityManager) use ($event, $phase, $voter, $teamIds): void {
            // Le verrou sur la phase sérialise le dépôt avec sa clôture : un
            // bulletin ne passe pas sous une phase qu'on vient de fermer.
            $entityManager->lock($phase, LockMode::PESSIMISTIC_WRITE);
            $entityManager->refresh($phase);

            if (!$phase->isActive()) {
                throw new InvalidSloganVote('Le vote du slogan n\'est pas ouvert.');
            }

            $entityManager->refresh($voter);

            if (ParticipantStatus::Active !== $voter->getStatus()) {
                throw new InvalidSloganVote('Tu n\'es plus dans la partie : ton bulletin ne compte pas.');
            }

            $votable = [];

            foreach ($this->box->votableFor($event, $voter) as $team) {
                $votable[$team->getId()->toRfc4122()] = $team;
            }

            $ballot = SloganBallot::of($teamIds, \array_keys($votable));

            $this->votes->clearBallotOf($phase, $voter);

            foreach ($ballot->teamIds as $index => $teamId) {
                $entityManager->persist(new SloganVote($phase, $voter, $votable[$teamId], $index + 1));
            }

            $entityManager->flush();
        });

        $this->bus->dispatch(new SloganVoteCast($event->getId(), $phase->getId()));
    }
}
