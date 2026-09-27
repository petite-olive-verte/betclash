<?php

declare(strict_types=1);

namespace App\Module\Betting\Domain;

use App\Module\Betting\Domain\Exception\InvalidBet;

/**
 * Le camp qu'un parieur tient sur un marché — et donc ceux qui lui sont
 * fermés (doc/06-paris-et-cotes.md §5, MVP-10b).
 *
 * On parie sur quelqu'un, on ne parie pas sur les deux : miser sur Alice puis
 * sur Bob dans le même duel, c'est se couvrir, et se couvrir vide le marché du
 * seul geste qu'il demande — choisir. Le plafond ne voit pas ça : il compte la
 * somme des mises du marché, tous camps confondus (ADR-005), jamais sur quel
 * camp elles portent.
 *
 * La règle s'énonce **« aucun autre camp tenu »**, et pas « un seul camp ».
 * C'est la même phrase qui répond juste dans les trois cas : rien de tenu, tout
 * est ouvert ; Alice tenue, Alice reste ouverte et Bob se ferme ; les deux
 * tenus — un état qu'aucun chemin de l'application ne produit plus, mais que des
 * mises antérieures peuvent porter — plus rien ne se pose, et le retrait est la
 * seule sortie, celle qui ramène vers la règle.
 *
 * Value object pur, à l'image de `StakeAllowance` : des scalaires en entrée,
 * aucune base, et la même réponse pour la garde de la pose et pour l'écran qui
 * grise le camp interdit.
 */
final readonly class CampCommitment
{
    /**
     * @param array<string, array{label: string, bets: int}> $camps
     */
    private function __construct(private array $camps)
    {
    }

    /**
     * @param array<string, array{label: string, bets: int}> $camps identifiant du camp => son libellé et le nombre de mises encore posées dessus
     */
    public static function fromCamps(array $camps): self
    {
        foreach ($camps as $id => $camp) {
            if ($camp['bets'] < 1) {
                throw new InvalidBet(\sprintf('Un camp tenu porte au moins une mise, pas %d (« %s »).', $camp['bets'], $id));
            }
        }

        return new self($camps);
    }

    /**
     * Ce camp est-il encore recevable ? — la garde, en une ligne : il l'est
     * tant qu'aucun **autre** camp n'est tenu.
     */
    public function allows(string $outcomeId): bool
    {
        return [] === \array_diff(\array_keys($this->camps), [$outcomeId]);
    }

    /**
     * Le camp tenu, quand il n'y en a qu'un — celui que l'écran coche d'avance,
     * puisque c'est le seul que le parieur peut jouer.
     */
    public function soleCamp(): ?string
    {
        return 1 === \count($this->camps) ? \array_key_first($this->camps) : null;
    }

    /**
     * Les libellés des camps tenus, pour que le refus les nomme.
     *
     * @return list<string>
     */
    public function labels(): array
    {
        return \array_values(\array_map(static fn (array $camp): string => $camp['label'], $this->camps));
    }

    /**
     * Le nombre de mises encore posées, tous camps confondus : le refus accorde
     * son pluriel dessus — trois mises sur Alice, « retire tes mises ».
     */
    public function betCount(): int
    {
        return \array_sum(\array_map(static fn (array $camp): int => $camp['bets'], $this->camps));
    }

    /**
     * Ce qu'on dit au parieur qui tient déjà un camp : sur le bulletin avant
     * qu'il essaie, et dans le refus s'il essaie quand même.
     *
     * La phrase vit ici pour être la **même** aux deux endroits — un écran qui
     * annonce autre chose que ce que la garde répond, c'est un joueur qui croit
     * avoir mal lu. Elle nomme le camp et dit le geste qui rend la main : un
     * refus qui se contente de dire non laisse devant un bouton mort.
     *
     * N'a de sens que sur un camp tenu ; l'appeler sur un parieur qui n'a rien
     * posé n'a rien à dire.
     */
    public function advice(): string
    {
        return \sprintf(
            'Tu as déjà misé sur %s. Retire %s pour changer de camp.',
            \implode(' et ', $this->labels()),
            $this->betCount() > 1 ? 'tes mises' : 'ta mise',
        );
    }

    public function isEmpty(): bool
    {
        return [] === $this->camps;
    }
}
