<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

use App\Module\Duels\Domain\Exception\InvalidPairingInput;

/**
 * Qui tient le joker en face du joueur seul (#135).
 *
 * Le joker n'est plus une place vide : c'est un joueur de la partie, et c'est
 * l'application qui le nomme — personne ne le choisit à la main. Quatre
 * critères, dans cet ordre :
 *
 * 1. le joueur seul est exclu, il ne peut pas être son propre joker ;
 * 2. celui qui a tenu le joker le moins souvent, pour que la charge tourne ;
 * 3. à égalité, un joueur que le joueur seul n'a pas encore affronté — une
 *    préférence, comme partout dans cette rotation (doc/08-appariement-suisse.md §4) ;
 * 4. à égalité encore, le tirage au sort.
 *
 * Domaine pur : le hasard du quatrième critère entre par `JokerDraw`, et sans
 * tirage fourni c'est le premier candidat qui est nommé — de quoi poser la
 * journée sur le papier deux fois pareil.
 */
final class JokerAppointment
{
    private function __construct()
    {
    }

    /**
     * @param list<string>                $field         l'effectif du tour, joueur seul compris
     * @param list<string>                $pastJokers    un nom par joker déjà tenu, répétitions comprises
     * @param array<string, list<string>> $pastOpponents joueur => adversaires déjà rencontrés
     */
    public static function name(
        string $lonePlayer,
        array $field,
        array $pastJokers = [],
        array $pastOpponents = [],
        ?JokerDraw $draw = null,
    ): string {
        $candidates = \array_values(\array_filter($field, static fn (string $player): bool => $player !== $lonePlayer));

        if ([] === $candidates) {
            throw new InvalidPairingInput('Le joueur seul ne peut pas tenir son propre joker : il faut un deuxième joueur.');
        }

        $candidates = self::leastLoaded($candidates, $pastJokers);
        $candidates = self::preferablyUnmet($candidates, $pastOpponents[$lonePlayer] ?? []);

        if (1 === \count($candidates)) {
            return $candidates[0];
        }

        return $draw instanceof JokerDraw ? $draw->pick($candidates) : $candidates[0];
    }

    /**
     * Ceux qui ont tenu le joker le moins souvent. Le compte se lit sur la
     * liste des jokers déjà tenus, où un joueur figure autant de fois qu'il en
     * a tenu.
     *
     * @param non-empty-list<string> $candidates
     * @param list<string>           $pastJokers
     *
     * @return non-empty-list<string>
     */
    private static function leastLoaded(array $candidates, array $pastJokers): array
    {
        $held = \array_combine($candidates, \array_map(
            static fn (string $candidate): int => \count(\array_filter($pastJokers, static fn (string $past): bool => $past === $candidate)),
            $candidates,
        ));

        $least = \min($held);
        $tied = \array_values(\array_filter($candidates, static fn (string $candidate): bool => $held[$candidate] === $least));

        // `$least` est le compte de l'un des candidats : au moins un le porte,
        // donc la liste ne peut pas sortir vide. Le filtre ne le prouve pas
        // tout seul, et l'ordre du cercle est conservé — c'est lui qui rend la
        // nomination reproductible quand aucun tirage n'est fourni.
        \assert([] !== $tied);

        return $tied;
    }

    /**
     * Ceux que le joueur seul n'a pas encore affrontés — s'il en reste. Une
     * préférence, et non une interdiction : quand tous l'ont déjà rencontré,
     * la liste passe entière au tirage plutôt que de se vider.
     *
     * @param non-empty-list<string> $candidates
     * @param list<string>           $met
     *
     * @return non-empty-list<string>
     */
    private static function preferablyUnmet(array $candidates, array $met): array
    {
        $unmet = \array_values(\array_filter($candidates, static fn (string $candidate): bool => !\in_array($candidate, $met, true)));

        return [] === $unmet ? $candidates : $unmet;
    }
}
