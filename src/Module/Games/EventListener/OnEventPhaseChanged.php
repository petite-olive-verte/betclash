<?php

declare(strict_types=1);

namespace App\Module\Games\EventListener;

use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Event\EventPhaseChanged;
use App\Module\Games\Service\TallyVotes;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Le scrutin se ferme, on dépouille (MVP-23, doc/03-flow-partie.md §7).
 *
 * C'est la **fermeture** de la phase qui déclenche, comme la fermeture de la
 * phase du dimanche annule les matchs qui ne se joueront pas
 * (`Teams\EventListener\OnEventPhaseChanged`) : le vote reste modifiable tant
 * que la phase dure, et il n'y a rien à compter avant la fin.
 *
 * Rien ne se déclenche à l'ouverture : un scrutin n'a pas besoin d'être
 * généré, il porte sa portée dans ses réglages.
 */
#[AsMessageHandler]
final readonly class OnEventPhaseChanged
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TallyVotes $tally,
    ) {
    }

    public function __invoke(EventPhaseChanged $changed): void
    {
        if (null === $changed->previousPhaseId) {
            return;
        }

        $phase = $this->entityManager->find(Phase::class, $changed->previousPhaseId);

        if (!$phase instanceof Phase || PhaseKind::Vote !== $phase->getKind()) {
            return;
        }

        ($this->tally)($phase);
    }
}
