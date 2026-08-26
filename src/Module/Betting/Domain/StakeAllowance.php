<?php

declare(strict_types=1);

namespace App\Module\Betting\Domain;

use App\Module\Betting\Domain\Exception\InvalidBet;

/**
 * Ce qu'un joueur a encore le droit de poser sur un marché
 * (doc/06-paris-et-cotes.md §5, doc/10-securite.md).
 *
 * Le plafond ne se calcule pas sur le solde courant mais sur le **solde de
 * référence** : le solde qu'on aurait sans les mises déjà engagées sur ce
 * marché. Sinon, miser quatre fois 20 % d'un solde qui rétrécit permettrait
 * d'y mettre bien plus que 20 % — c'est le contournement que la règle vise.
 *
 * Value object pur : trois entiers en entrée, aucune base.
 */
final readonly class StakeAllowance
{
    /** Le plafond en millièmes : `numeric(4,3)` en base, donc trois décimales. */
    private const int PER_MILLE = 1000;

    private function __construct(
        private int $balance,
        private int $alreadyStaked,
        private int $ratioPerMille,
    ) {
    }

    /**
     * @param int   $balance       le solde courant, mises de ce marché déjà déduites
     * @param int   $alreadyStaked la somme des mises encore posées sur ce marché
     * @param float $maxStakeRatio la part maximale, copiée du marché
     */
    public static function fromBalance(int $balance, int $alreadyStaked, float $maxStakeRatio): self
    {
        if ($alreadyStaked < 0) {
            throw new InvalidBet(\sprintf('Une somme de mises ne peut pas être négative (%d).', $alreadyStaked));
        }

        if ($maxStakeRatio <= 0.0 || $maxStakeRatio > 1.0) {
            throw new InvalidBet(\sprintf('Le plafond de mise est une part, entre 0 exclu et 1 : %s.', $maxStakeRatio));
        }

        return new self($balance, $alreadyStaked, (int) \round($maxStakeRatio * self::PER_MILLE));
    }

    /** Le solde d'avant le marché : c'est lui que le plafond regarde. */
    public function reference(): int
    {
        return $this->balance + $this->alreadyStaked;
    }

    /**
     * Le plafond, arrondi au jeton inférieur.
     *
     * L'arrondi se fait sur des entiers : `floor(3000 × 0.009)` rend 26 en
     * flottant là où la part vaut 27, et un joueur perdrait un jeton de marge
     * sans que personne ne sache pourquoi.
     */
    public function cap(): int
    {
        $reference = $this->reference();

        return $reference <= 0 ? 0 : \intdiv($reference * $this->ratioPerMille, self::PER_MILLE);
    }

    /**
     * La plus grosse mise que le plafond accepte encore — le montant du bouton
     * « max » du ticket (MVP-11).
     *
     * Elle ne dépasse jamais la poche : le plafond étant une part du solde de
     * référence, `floor((solde + engagé) × part) − engagé ≤ solde` dès que la
     * part tient dans ]0, 1]. Un joueur dans le rouge n'a donc rien à poser,
     * sans qu'on ait à le dire deux fois.
     */
    public function remaining(): int
    {
        return \max(0, $this->cap() - $this->alreadyStaked);
    }

    public function allows(int $amount): bool
    {
        return $amount > 0 && $amount <= $this->remaining();
    }
}
