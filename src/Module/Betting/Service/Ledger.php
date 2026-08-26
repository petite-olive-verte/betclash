<?php

declare(strict_types=1);

namespace App\Module\Betting\Service;

use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Repository\LedgerEntryRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * La seule porte d'entrée du livre de comptes. Elle n'offre qu'un geste —
 * ajouter — parce que c'est le seul qui existe : rien ne se corrige, tout
 * s'ajoute (doc/01-architecture.md §1).
 *
 * L'écriture est idempotente : rejouer un message déjà traité rend l'entrée
 * d'origine sans en créer une seconde. L'index unique sur la clé reste le
 * dernier mot ; deux appels vraiment simultanés sur la même clé feront
 * remonter la violation à l'appelant, qui tient la transaction.
 */
final readonly class Ledger
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private LedgerEntryRepository $entries,
    ) {
    }

    public function append(LedgerEntry $entry): LedgerEntry
    {
        $already = $this->entries->findOneByIdempotencyKey($entry->getIdempotencyKey());

        if (null !== $already) {
            return $already;
        }

        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }
}
