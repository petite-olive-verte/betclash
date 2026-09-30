<?php

declare(strict_types=1);

namespace App\Module\Betting\Service;

use App\Module\Betting\Domain\IdempotencyKey;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Core\Entity\Participant;
use App\Shared\Config\BetclashConfig;

/**
 * La cagnotte de départ d'un participant (MVP-07).
 *
 * Deux moments l'écrivent : l'arrivée dans la partie, et la relance, qui rend
 * à chacun la mise de départ dans la partie neuve (#147). La clé d'idempotence
 * porte l'identifiant du participant, et un homologue de relance est un
 * participant neuf : la seconde écriture n'écrase donc pas la première, elle
 * appartient à une autre partie.
 */
final readonly class CreditStartingTokens
{
    public function __construct(
        private Ledger $ledger,
        private BetclashConfig $config,
    ) {
    }

    public function __invoke(Participant $participant): void
    {
        $amount = $this->config->betting->startingTokens;

        if ($amount <= 0) {
            return;
        }

        $this->ledger->append(new LedgerEntry(
            $participant->getEvent(),
            $participant,
            $amount,
            LedgerKind::StartingTokens,
            IdempotencyKey::startingTokens($participant->getId()),
            \sprintf('+%d · cagnotte de départ', $amount),
        ));
    }
}
