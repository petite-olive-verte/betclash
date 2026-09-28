<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

use App\Module\Duels\Domain\Exception\InvalidPairingInput;

/**
 * Le round-robin d'un jeu, joueur par joueur (MVP-13c, #123,
 * doc/08-appariement-suisse.md).
 *
 * Un jeu donne autant de tours qu'il en faut pour que chaque joueur affronte
 * tous les autres une fois **sur ce jeu**. C'est la **méthode du cercle**, celle
 * que `Teams\Domain\RoundRobin` déroule déjà pour les équipes le dimanche : on
 * fige la première place, on apparie les extrémités vers le centre, et les
 * autres tournent d'un cran à chaque tour. Un produit croisé naïf passerait
 * « chaque paire une fois » en enchaînant trois duels au premier joueur.
 *
 * Domaine pur : ni base, ni framework, ni horloge, ni aléa. L'ordre d'entrée
 * suffit — même effectif, même ordre, même round-robin.
 */
final class PlayerRoundRobin
{
    /**
     * La place vide d'un effectif impair. Chez les équipes, elle **omet** le
     * match et repose celle d'en face ; ici elle donne un **joker**, parce que
     * l'organisateur ne veut pas de repos (#123). Divergence voulue : les deux
     * implémentations ne se fusionnent pas sans y repenser.
     */
    private const string JOKER = "\0joker";

    private function __construct()
    {
    }

    /**
     * Combien de tours il faut pour que chacun ait affronté tous les autres :
     * N−1 à effectif pair, N à effectif impair — la place vide en ajoute un.
     *
     * Le desk s'en sert pour dire où en est le round-robin sans le dérouler.
     */
    public static function rounds(int $players): int
    {
        if ($players < 2) {
            return 0;
        }

        return 0 === $players % 2 ? $players - 1 : $players;
    }

    /**
     * Tous les tours du round-robin, dans l'ordre.
     *
     * @param list<string> $playerIds les joueurs, dans leur ordre d'arrivée
     *
     * @return list<Pairing>
     */
    public static function of(array $playerIds): array
    {
        $seen = [];
        foreach ($playerIds as $playerId) {
            if (isset($seen[$playerId])) {
                throw new InvalidPairingInput(\sprintf('Le joueur « %s » figure deux fois dans l\'effectif.', $playerId));
            }
            $seen[$playerId] = true;
        }

        if (\count($playerIds) < 2) {
            return [];
        }

        $circle = $playerIds;

        if (0 !== \count($circle) % 2) {
            $circle[] = self::JOKER;
        }

        $size = \count($circle);
        $rounds = [];

        for ($round = 0; $round < $size - 1; ++$round) {
            $duels = [];

            for ($seat = 0; $seat < \intdiv($size, 2); ++$seat) {
                $duels[] = self::duel($circle[$seat], $circle[$size - 1 - $seat], $seat + 1);
            }

            $rounds[] = new Pairing($duels);
            $circle = self::rotate($circle);
        }

        return $rounds;
    }

    /**
     * Le tour que le desk s'apprête à publier : celui du rang `$index` dans le
     * round-robin du jeu, le rang valant le nombre de tours déjà publiés.
     *
     * `$pastOpponents` dit qui s'est déjà rencontré **sur ce jeu**. À effectif
     * constant, le cercle n'y ramène jamais personne ; après un forfait ou
     * l'arrivée d'un retardataire, il change de taille et une paire peut
     * revenir. Elle revient alors **déclarée** : le duel porte sa relaxation et
     * le tour son avertissement (doc/08-appariement-suisse.md §4).
     *
     * @param list<string>                $playerIds     les joueurs, dans leur ordre d'arrivée
     * @param array<string, list<string>> $pastOpponents joueur => adversaires déjà rencontrés sur ce jeu
     */
    public static function round(array $playerIds, int $index, array $pastOpponents = []): Pairing
    {
        $rounds = self::of($playerIds);

        if ($index < 0 || !isset($rounds[$index])) {
            throw new InvalidPairingInput(\sprintf('Le round-robin de %d joueurs compte %d tours : il n\'y a pas de tour %d.', \count($playerIds), \count($rounds), $index + 1));
        }

        return self::declaring($rounds[$index], $pastOpponents);
    }

    /**
     * Le tour, avec ce qu'il a fallu relâcher pour le poser — et la phrase que
     * le commissaire lit avant de publier.
     *
     * @param array<string, list<string>> $pastOpponents
     */
    private static function declaring(Pairing $round, array $pastOpponents): Pairing
    {
        $duels = [];
        $rematches = 0;

        foreach ($round->duels as $duel) {
            if (null !== $duel->b && \in_array($duel->b, $pastOpponents[$duel->a] ?? [], true)) {
                ++$rematches;
                $duels[] = new PairedDuel($duel->a, $duel->b, $duel->position, [Relaxation::Rematch]);

                continue;
            }

            $duels[] = $duel;
        }

        return new Pairing($duels, $rematches > 0 ? [Relaxation::Rematch->label($rematches)] : []);
    }

    /**
     * Le duel d'une place du cercle. Le joueur réel passe toujours en camp A :
     * un joker n'a pas de camp, et l'écran comme la base lisent l'adversaire
     * sur B.
     */
    private static function duel(string $left, string $right, int $position): PairedDuel
    {
        if (self::JOKER === $right) {
            return new PairedDuel($left, null, $position);
        }

        if (self::JOKER === $left) {
            return new PairedDuel($right, null, $position);
        }

        return new PairedDuel($left, $right, $position);
    }

    /**
     * La première place ne bouge pas ; les autres tournent d'un cran. C'est
     * tout le mécanisme du cercle.
     *
     * @param list<string> $circle
     *
     * @return list<string>
     */
    private static function rotate(array $circle): array
    {
        $fixed = \array_shift($circle);
        $last = \array_pop($circle);

        \assert(null !== $fixed && null !== $last);

        return [$fixed, $last, ...$circle];
    }
}
