<?php

declare(strict_types=1);

namespace App\Module\Duels\EventListener;

use App\Module\Core\Entity\Phase;
use App\Module\Core\Event\EventPhaseChanged;
use App\Module\Duels\Repository\DuelRepository;
use App\Module\Duels\Service\CancelDuel;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * La phase qui se ferme emporte ses duels non joués
 * (doc/03-flow-partie.md §2).
 *
 * doc/03 §2 parle aussi des marchés encore ouverts de la phase précédente ;
 * un marché ne connaît pas les phases, il connaît son sujet. La cascade passe
 * donc **par les duels** : chaque annulation rend ses mises, par le chemin
 * ordinaire de `DuelCancelled`. Rien à ajouter côté Betting, rien à retirer du
 * livre de comptes.
 *
 * Un duel réglé n'est pas touché : il a eu lieu, ses points sont acquis et ses
 * gains versés.
 */
#[AsMessageHandler]
final readonly class OnEventPhaseChanged
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private DuelRepository $duels,
        private CancelDuel $cancelDuel,
    ) {
    }

    public function __invoke(EventPhaseChanged $changed): void
    {
        if (null === $changed->previousPhaseId) {
            return;
        }

        $phase = $this->entityManager->find(Phase::class, $changed->previousPhaseId);

        if (!$phase instanceof Phase) {
            return;
        }

        foreach ($this->duels->unplayedOfPhase($phase) as $duel) {
            ($this->cancelDuel)($duel, \sprintf('Phase « %s » close : ce duel ne se jouera pas.', $phase->getLabel()));
        }
    }
}
