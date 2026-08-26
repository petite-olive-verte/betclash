<?php

declare(strict_types=1);

namespace App\Module\Betting\Domain;

use App\Module\Betting\Domain\Exception\InvalidSettlement;

/**
 * Une mise, telle que le calcul la voit : un identifiant, un camp, un montant
 * (doc/12-glossaire.md — « Mise / Pari »).
 *
 * C'est l'ombre pure de la future entité `Bet` : le domaine calcule les cotes
 * et les gains sans rien savoir de Doctrine, et le service de règlement se
 * chargera de traduire ses lignes en écritures du livre de comptes.
 */
final readonly class PlacedBet
{
    public function __construct(
        public string $id,
        public string $outcomeId,
        public int $amount,
    ) {
        if ('' === \trim($id)) {
            throw new InvalidSettlement('Une mise a besoin d\'un identifiant.');
        }

        if ('' === \trim($outcomeId)) {
            throw new InvalidSettlement('Une mise a besoin d\'un camp.');
        }

        if ($amount <= 0) {
            throw new InvalidSettlement(\sprintf('Une mise porte sur au moins un jeton, pas %d.', $amount));
        }
    }
}
