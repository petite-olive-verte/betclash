<?php

declare(strict_types=1);

namespace App\Module\Teams\EventListener;

use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Event\EventPhaseChanged;
use App\Module\Teams\Repository\TeamMatchRepository;
use App\Module\Teams\Service\CancelTeamMatch;
use App\Module\Teams\Service\GenerateTeamMatches;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * Le programme touche au dimanche (MVP-21, doc/03-flow-partie.md §2 et §6).
 *
 * Deux gestes, aux deux bouts de la phase des matchs d'équipe :
 *
 * - elle **s'ouvre** : le round robin se génère, et les marchés avec lui ;
 * - elle **se ferme** : ses matchs non joués sont annulés, chacun rendant ses
 *   mises par le chemin ordinaire de `TeamMatchCancelled`. C'est la symétrie
 *   exacte de ce que `Duels\EventListener\OnEventPhaseChanged` fait des duels
 *   d'un samedi, et pour la même raison : un marché ne connaît pas les
 *   phases, il connaît son sujet, donc la cascade passe par les matchs.
 *
 * Un match réglé n'est pas touché : il a eu lieu, ses primes sont versées.
 *
 * La fermeture est traitée **avant** l'ouverture, parce que c'est l'ordre où
 * elles arrivent dans la vraie vie et que `ChangePhase` les annonce ensemble.
 */
#[AsMessageHandler]
final readonly class OnEventPhaseChanged
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TeamMatchRepository $matches,
        private GenerateTeamMatches $generate,
        private CancelTeamMatch $cancel,
    ) {
    }

    public function __invoke(EventPhaseChanged $changed): void
    {
        $this->closes($this->phase($changed->previousPhaseId));
        $this->opens($this->phase($changed->nextPhaseId));
    }

    private function closes(?Phase $phase): void
    {
        if (!$phase instanceof Phase || PhaseKind::TeamMatches !== $phase->getKind()) {
            return;
        }

        foreach ($this->matches->pendingOfPhase($phase) as $match) {
            ($this->cancel)($match, \sprintf('Phase « %s » close : ce match ne se jouera pas.', $phase->getLabel()));
        }
    }

    private function opens(?Phase $phase): void
    {
        if (!$phase instanceof Phase || PhaseKind::TeamMatches !== $phase->getKind()) {
            return;
        }

        ($this->generate)($phase->getEvent());
    }

    private function phase(?Uuid $phaseId): ?Phase
    {
        return null === $phaseId ? null : $this->entityManager->find(Phase::class, $phaseId);
    }
}
