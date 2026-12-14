<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Teams\Domain\Exception\InvalidTeam;
use App\Module\Teams\Domain\Slogan;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Event\SloganWritten;
use App\Module\Teams\Repository\TeamMemberRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Le slogan d'une équipe (#279, ADR-060).
 *
 * Tout membre l'écrit depuis son téléphone, et la dernière version gagne : il
 * n'y a pas de capitaine pour trancher. Le desk le corrige (une faute, un
 * slogan déplacé). Les deux gestes passent par les mêmes règles : la phase
 * Slogans ouverte ou passée, la partie en cours, un texte de 1 à 140
 * caractères.
 */
final readonly class WriteSlogan
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TeamMemberRepository $members,
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * @throws InvalidTeam un joueur sans équipe, la phase fermée, un texte vide ou trop long
     */
    public function byMember(Event $event, Participant $author, string $slogan): Team
    {
        $team = $this->members->of($event, $author)?->getTeam();

        if (null === $team) {
            throw new InvalidTeam('Tu n\'es dans aucune équipe : le slogan s\'écrit pour la sienne. Demande au commissaire de te placer.');
        }

        return $this->write($team, $slogan);
    }

    /**
     * @throws InvalidTeam la phase fermée, un texte vide ou trop long
     */
    public function byDesk(Team $team, string $slogan): Team
    {
        return $this->write($team, $slogan);
    }

    private function write(Team $team, string $slogan): Team
    {
        $event = $team->getEvent();

        if (!$event->takesSlogans()) {
            throw new InvalidTeam(self::closed($event));
        }

        $slogan = Slogan::from($slogan);

        $this->entityManager->wrapInTransaction(static function (EntityManagerInterface $entityManager) use ($event, $team, $slogan): void {
            // Le verrou sur la phase du vote sérialise l'écriture avec son
            // ouverture (#280) : un slogan ne change pas sous les yeux des
            // premiers votants.
            foreach ($event->getPhases() as $phase) {
                if (PhaseKind::SloganVote === $phase->getKind()) {
                    $entityManager->lock($phase, LockMode::PESSIMISTIC_WRITE);
                    $entityManager->refresh($phase);
                }
            }

            if (!$event->takesSlogans()) {
                throw new InvalidTeam(self::closed($event));
            }

            $team->writeSlogan($slogan);
            $entityManager->flush();
        });

        $this->bus->dispatch(new SloganWritten($event->getId(), $team->getId()));

        return $team;
    }

    /** Pourquoi le slogan ne s'écrit pas, selon où en est la partie. */
    private static function closed(Event $event): string
    {
        if ($event->slogansAreFrozen()) {
            return 'Le vote du slogan est ouvert : les slogans sont figés.';
        }

        return $event->writesSlogans()
            ? 'Les slogans ne s\'écrivent pas encore : la phase Slogans n\'est pas ouverte.'
            : 'Cette partie n\'a pas de phase Slogans.';
    }
}
