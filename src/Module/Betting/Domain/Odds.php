<?php

declare(strict_types=1);

namespace App\Module\Betting\Domain;

use App\Module\Betting\Domain\Exception\InvalidOdds;

/**
 * Les cotes d'un marché en pari mutuel (doc/06-paris-et-cotes.md §3).
 *
 * Personne ne les fixe : la cote d'un camp est le rapport entre la cagnotte
 * entière et celle du camp, donc elle bouge à chaque mise. Plus un camp est
 * chargé, moins il paie. La maison n'y prend rien : elle apporte l'amorce, et
 * cette amorce compte dans les cagnottes comme n'importe quel jeton.
 *
 * Value object pur : aucune base, aucun framework, tout est calculé sur les
 * cagnottes qu'on lui donne — mises des joueurs, amorce et boost confondus.
 */
final readonly class Odds
{
    /** @param array<string, int> $pools outcomeId => total misé, maison comprise */
    private function __construct(private array $pools)
    {
    }

    /**
     * @param array<string, int> $pools outcomeId => total misé, maison comprise
     */
    public static function fromPools(array $pools): self
    {
        if ([] === $pools) {
            throw new InvalidOdds('Un marché sans camp n\'a pas de cote.');
        }

        foreach ($pools as $outcomeId => $amount) {
            if ($amount < 0) {
                throw new InvalidOdds(\sprintf('La cagnotte du camp « %s » ne peut pas être négative (%d).', $outcomeId, $amount));
            }
        }

        return new self($pools);
    }

    /**
     * Les camps du marché, dans l'ordre où ils ont été posés.
     *
     * @return list<string>
     */
    public function outcomes(): array
    {
        return \array_map(\strval(...), \array_keys($this->pools));
    }

    /** La cagnotte du marché entier. */
    public function total(): int
    {
        return \array_sum($this->pools);
    }

    /** La cagnotte d'un camp. */
    public function pool(string $outcomeId): int
    {
        return $this->pools[$outcomeId]
            ?? throw new InvalidOdds(\sprintf('Le camp « %s » n\'appartient pas à ce marché.', $outcomeId));
    }

    /**
     * La cote décimale : ce que rapporte un jeton misé sur ce camp, mise
     * comprise. Toujours ≥ 1 dès qu'un jeton est posé ; un camp que personne
     * ne tient n'a pas de cote et renvoie 0.
     */
    public function decimal(string $outcomeId): float
    {
        $pool = $this->pool($outcomeId);

        return 0 === $pool ? 0.0 : $this->total() / $pool;
    }

    /**
     * La part du camp dans la cagnotte — « 78 % des jetons sont sur Alice ».
     * En mutuel, cette information *est* la cote.
     */
    public function share(string $outcomeId): float
    {
        $total = $this->total();

        return 0 === $total ? 0.0 : $this->pool($outcomeId) / $total;
    }

    /**
     * Ce que touche une mise de ce montant sur ce camp, aux cotes actuelles :
     * `ceil(mise × total / cagnotte du camp)`.
     *
     * L'arrondi est fait sur des entiers, jamais sur le produit d'un flottant :
     * `7 × (29 / 7)` vaut 29,000000000000004 en flottant, donc 30 après `ceil`,
     * et le seul parieur d'un camp toucherait un jeton de plus que la cagnotte.
     */
    public function payout(string $outcomeId, int $stake): int
    {
        if ($stake <= 0) {
            throw new InvalidOdds(\sprintf('Une mise porte sur au moins un jeton, pas %d.', $stake));
        }

        $pool = $this->pool($outcomeId);

        if (0 === $pool) {
            throw new InvalidOdds(\sprintf('Le camp « %s » est vide : il n\'y a rien à répartir.', $outcomeId));
        }

        return \intdiv($stake * $this->total() - 1, $pool) + 1;
    }

    /**
     * Le gain potentiel affiché au joueur : la cote est recalculée **en
     * comptant la mise qu'il s'apprête à poser**, sinon on lui promettrait un
     * gain que sa propre mise vient de diluer.
     *
     * Reste indicatif : la cote qui règle le marché est celle de la fermeture.
     */
    public function potentialPayout(string $outcomeId, int $stake): int
    {
        return $this->withStake($outcomeId, $stake)->payout($outcomeId, $stake);
    }

    /** Les cotes telles qu'elles seront une fois cette mise posée. */
    public function withStake(string $outcomeId, int $stake): self
    {
        if ($stake <= 0) {
            throw new InvalidOdds(\sprintf('Une mise porte sur au moins un jeton, pas %d.', $stake));
        }

        $pools = $this->pools;
        $pools[$outcomeId] = $this->pool($outcomeId) + $stake;

        return new self($pools);
    }
}
