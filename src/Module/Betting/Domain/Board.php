<?php

declare(strict_types=1);

namespace App\Module\Betting\Domain;

use App\Module\Betting\Domain\Exception\InvalidOdds;

/**
 * Le tableau d'un marché : ce que la page joueur affiche des cotes, camp par
 * camp (MVP-11, artboard « Joueur · Marché ouvert »).
 *
 * C'est la traduction d'`Odds` en lignes prêtes à poser sur des tuiles. Elle
 * vit ici, en domaine pur, plutôt que dans le Twig : une part arrondie ou une
 * cagnotte totale sont des calculs, et un calcul se teste sans base.
 *
 * L'ordre des lignes est celui des camps du marché, jamais celui des cotes :
 * les deux tuiles ne doivent pas s'échanger de place à chaque mise.
 */
final readonly class Board
{
    /**
     * @param list<BoardRow> $rows
     */
    private function __construct(
        public array $rows,
        public int $total,
        private Odds $odds,
    ) {
    }

    /**
     * @param array<string, string> $labels outcomeId => libellé, dans l'ordre d'affichage
     */
    public static function fromOdds(Odds $odds, array $labels): self
    {
        if ([] === $labels) {
            throw new InvalidOdds('Un marché sans camp n\'a pas de tableau.');
        }

        $rows = [];

        foreach ($labels as $outcomeId => $label) {
            $rows[] = new BoardRow(
                $outcomeId,
                $label,
                $odds->pool($outcomeId),
                $odds->decimal($outcomeId),
                $odds->share($outcomeId),
            );
        }

        return new self($rows, $odds->total(), $odds);
    }

    /**
     * Ce qu'une mise déjà posée rapporterait si le marché fermait maintenant.
     *
     * Indicatif, et l'écran le dit : la cote qui paie est celle de la
     * fermeture (doc/06-paris-et-cotes.md §3).
     */
    public function payout(string $outcomeId, int $stake): int
    {
        return $this->odds->payout($outcomeId, $stake);
    }

    /**
     * Le gain qu'on affiche sur le ticket, **en comptant la mise qu'on
     * s'apprête à poser** : c'est `Odds::potentialPayout()`, que le ticket
     * refait en direct à chaque chiffre tapé (#162).
     */
    public function potentialPayout(string $outcomeId, int $stake): int
    {
        return $this->odds->potentialPayout($outcomeId, $stake);
    }

    /** Ce camp est-il de ce tableau ? — la question que `row()` pose en levant. */
    public function has(string $outcomeId): bool
    {
        foreach ($this->rows as $row) {
            if ($row->outcomeId === $outcomeId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Le premier camp du tableau, celui que le bulletin coche à défaut d'autre
     * raison. `fromOdds()` refuse un tableau sans camp, mais le parcours des
     * lignes reste caché ici plutôt que chez l'appelant.
     */
    public function firstCamp(): ?string
    {
        return ($this->rows[0] ?? null)?->outcomeId;
    }

    public function row(string $outcomeId): BoardRow
    {
        foreach ($this->rows as $row) {
            if ($row->outcomeId === $outcomeId) {
                return $row;
            }
        }

        throw new InvalidOdds(\sprintf('Le camp « %s » n\'est pas sur ce tableau.', $outcomeId));
    }
}
