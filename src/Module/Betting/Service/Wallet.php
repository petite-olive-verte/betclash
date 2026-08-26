<?php

declare(strict_types=1);

namespace App\Module\Betting\Service;

use App\Module\Betting\Contract\BalanceReaderInterface;
use App\Module\Betting\Repository\LedgerEntryRepository;
use App\Module\Core\Entity\Participant;

/**
 * La cagnotte d'un joueur : ce qu'il lui reste à miser. Elle se lit, elle ne
 * s'écrit pas — écrire, c'est ajouter une ligne au livre par `Ledger`.
 */
final readonly class Wallet implements BalanceReaderInterface
{
    public function __construct(private LedgerEntryRepository $entries)
    {
    }

    public function balance(Participant $participant): int
    {
        return $this->entries->balance($participant);
    }
}
