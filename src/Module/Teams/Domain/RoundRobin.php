<?php

declare(strict_types=1);

namespace App\Module\Teams\Domain;

use App\Module\Teams\Domain\Exception\InvalidTeamRound;

/**
 * Chaque équipe affronte toutes les autres, une fois (doc/12-glossaire.md,
 * doc/03-flow-partie.md §6).
 *
 * La **méthode du cercle**, et non un produit croisé : on fige la première
 * équipe, on apparie les extrémités vers le centre, et on fait tourner les
 * autres d'un cran à chaque tour. C'est ce que le §6 demande — « ordonnés
 * pour que chaque équipe joue à intervalles réguliers » — et ce qu'un
 * `foreach` imbriqué trahirait : il ferait enchaîner trois matchs à la
 * première équipe pendant que la dernière attend le troisième.
 *
 * Le cercle sort **tour par tour** depuis #148 : un jeu d'équipe donne un
 * tour, où chaque équipe joue une fois, et le desk en publie un à la fois.
 * Deux matchs d'un même tour n'ont aucune équipe en commun ; à la charnière
 * entre deux tours, deux matchs de suite peuvent en partager une.
 *
 * Un effectif impair reçoit une équipe fantôme : celle qui l'affronte se
 * repose ce tour-là, et son match est simplement omis.
 */
final class RoundRobin
{
    /** L'équipe fantôme d'un effectif impair : personne ne la rencontre. */
    private const string BYE = "\0bye";

    private function __construct()
    {
    }

    /**
     * Le tour que le desk s'apprête à publier : celui du rang `$index`, le rang
     * valant le nombre de tours d'équipes déjà publiés (#148).
     *
     * Un jeu donne un seul tour, où chaque équipe joue une fois, et
     * l'adversaire tourne d'un jeu au suivant. C'est la règle du samedi
     * (`Duels\Domain\PlayerRoundRobin::round()`), appliquée aux équipes.
     *
     * `$pastOpponents` dit qui s'est déjà rencontré dans la partie. Une paire
     * qui revient, par le bouclage, revient **déclarée** : le match porte sa
     * relaxation et le tour sa phrase (ADR-018 item 3).
     *
     * @param list<string>                $teamIds       les équipes, dans l'ordre de leur rang
     * @param array<string, list<string>> $pastOpponents équipe => adversaires déjà rencontrés dans la partie
     */
    public static function round(array $teamIds, int $index, array $pastOpponents = []): TeamRoundPairing
    {
        if ($index < 0) {
            throw new InvalidTeamRound(\sprintf('Le rang d\'un tour se compte à partir de zéro : %d tombe avant le premier.', $index));
        }

        if (\count($teamIds) !== \count(\array_unique($teamIds))) {
            throw new InvalidTeamRound('Une équipe figure deux fois parmi celles à apparier.');
        }

        if (\count($teamIds) < 2) {
            throw new InvalidTeamRound(\sprintf('Il faut au moins deux équipes pour tirer un tour du cercle, et il y en a %d.', \count($teamIds)));
        }

        $rounds = self::of($teamIds);

        // Le cercle boucle : le catalogue d'équipe peut compter plus de jeux
        // que le cercle n'a de tours, et la revanche est permise.
        $round = $rounds[$index % \count($rounds)];

        $matches = [];
        $rematches = 0;

        foreach ($round->matches as $match) {
            if (!\in_array($match->b, $pastOpponents[$match->a] ?? [], true)) {
                $matches[] = $match;

                continue;
            }

            $matches[] = new TeamPairing($match->number, $match->a, $match->b, [TeamPairing::REMATCH]);
            ++$rematches;
        }

        return new TeamRoundPairing($matches, $round->resting, 0 === $rematches ? [] : [\sprintf(
            '%d match%s entre équipes qui se sont déjà rencontrées',
            $rematches,
            $rematches > 1 ? 's' : '',
        )]);
    }

    /**
     * Les tours du cercle, l'un après l'autre. Chaque équipe joue une fois par
     * tour, sauf celle qui se repose à nombre impair ; les matchs d'un tour
     * sont numérotés de 1 à n dans leur ordre de passage.
     *
     * Moins de deux équipes ne font aucun tour.
     *
     * @param list<string> $teamIds les équipes, dans l'ordre de leur rang
     *
     * @return list<TeamRoundPairing>
     */
    public static function of(array $teamIds): array
    {
        if (\count($teamIds) < 2) {
            return [];
        }

        $circle = $teamIds;

        if (0 !== \count($circle) % 2) {
            $circle[] = self::BYE;
        }

        $size = \count($circle);
        $rounds = [];

        for ($round = 0; $round < $size - 1; ++$round) {
            $matches = [];
            $resting = null;

            for ($seat = 0; $seat < \intdiv($size, 2); ++$seat) {
                $a = $circle[$seat];
                $b = $circle[$size - 1 - $seat];

                if (self::BYE === $a || self::BYE === $b) {
                    $resting = self::BYE === $a ? $b : $a;

                    continue;
                }

                $matches[] = new TeamPairing(\count($matches) + 1, $a, $b);
            }

            $rounds[] = new TeamRoundPairing($matches, $resting);
            $circle = self::rotate($circle);
        }

        return $rounds;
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
