<?php

declare(strict_types=1);

namespace App\Module\Betting\Contract;

use App\Module\Core\Entity\Participant;

/**
 * Ce que Betting laisse lire aux autres modules : un solde, rien d'autre. Un
 * module n'importe d'un autre que ses évènements et ses contrats
 * (doc/01-architecture.md §3.4) — l'écran joueur affiche la cagnotte sans rien
 * savoir du livre de comptes.
 */
interface BalanceReaderInterface
{
    public function balance(Participant $participant): int;
}
