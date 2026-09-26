<?php

declare(strict_types=1);

namespace App\Module\Titles\EventListener;

use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Event\EventPhaseChanged;
use App\Module\Titles\Service\ComputeTitles;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * La remise des prix s'ouvre : les cinq titres se calculent (MVP-24,
 * doc/03-flow-partie.md §8).
 *
 * `priority: -100` est une **assurance d'ordre**, pas une dépendance. Trois
 * autres écouteurs suivent le même évènement, et aucun d'eux n'annule ni ne
 * rembourse quoi que ce soit au moment précis où la cérémonie s'ouvre — la
 * phase qui se ferme est un scrutin, et le dépouillement lit des phases déjà
 * closes et écrites avant le dispatch. Passer en dernier ne change donc rien
 * aujourd'hui ; ça évite d'avoir à y repenser le jour où un remboursement
 * s'ajoutera sur cette transition, quand un net de paris à moitié écrit
 * coûterait un titre à quelqu'un.
 */
#[AsMessageHandler(priority: -100)]
final readonly class OnEventPhaseChanged
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ComputeTitles $compute,
    ) {
    }

    public function __invoke(EventPhaseChanged $changed): void
    {
        $phase = $this->phase($changed->nextPhaseId);

        if (!$phase instanceof Phase || PhaseKind::Ceremony !== $phase->getKind()) {
            return;
        }

        ($this->compute)($phase->getEvent());
    }

    private function phase(?Uuid $phaseId): ?Phase
    {
        return $phaseId instanceof Uuid ? $this->entityManager->find(Phase::class, $phaseId) : null;
    }
}
