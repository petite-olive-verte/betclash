<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

use App\Module\Duels\Domain\Exception\InvalidPairingInput;

/**
 * La rotation des adversaires, joueur par joueur (MVP-13d, #133,
 * doc/08-appariement-suisse.md).
 *
 * Un jeu donne **un seul tour**, et le cran de la rotation avance d'un jeu au
 * suivant : chacun reçoit un adversaire qu'il n'a pas encore rencontré tant que
 * le catalogue ne dépasse pas le cercle. C'est la **méthode du cercle**, celle
 * que `Teams\Domain\RoundRobin` déroule déjà pour les équipes le dimanche : on
 * fige la première place, on apparie les extrémités vers le centre, et les
 * autres tournent d'un cran à chaque tour. Un produit croisé naïf passerait
 * « chaque paire une fois » en enchaînant trois duels au premier joueur.
 *
 * La classe garde le nom de **round-robin** : sur N−1 jeux à effectif pair,
 * chacun aura bien affronté tous les autres une fois. La rotation est simplement
 * étalée sur la journée au lieu d'une seule épreuve (ADR-025).
 *
 * Domaine pur : ni base, ni framework, ni horloge, ni aléa. L'ordre d'entrée
 * suffit — même effectif, même ordre, même rotation.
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
     * La longueur du cercle : N−1 tours à effectif pair, N à effectif impair —
     * la place vide en ajoute un. C'est le nombre de jeux au bout duquel chacun
     * a affronté tous les autres, et celui au-delà duquel la rotation boucle.
     *
     * Le nom dit « cercle » et non « tours » : depuis #133, le nombre de tours
     * du samedi vient du catalogue, pas de l'effectif — c'est
     * `Games\Service\CatalogueReading::rounds()` qui le porte, et deux méthodes
     * homonymes pour des grandeurs inverses se confondraient.
     *
     * `betclash:simulate` s'en sert pour dire, à côté des revanches qu'elle
     * compte, combien de tours le cercle tenait — sans le dérouler.
     */
    public static function circleLength(int $players): int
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
     * Le tour que le desk s'apprête à publier : celui du rang `$index` dans la
     * **partie**, le rang valant le nombre de tours déjà publiés (#133).
     *
     * Un jeu donne un seul tour, et la rotation avance d'un cran d'un jeu au
     * suivant. Le catalogue peut donc dépasser le cercle — à quatre joueurs il
     * compte trois tours, et le samedi en compte huit — et le cercle **boucle**
     * alors, la revanche étant permise par la règle. Le modulo vit ici parce que
     * c'est ici qu'on sait combien de tours le cercle compte.
     *
     * `$pastOpponents` dit qui s'est déjà rencontré **dans la partie**. Une paire
     * qui revient — par le bouclage, ou parce qu'un forfait a changé la taille
     * du cercle — revient **déclarée** : le duel porte sa relaxation et le tour
     * son avertissement (doc/08-appariement-suisse.md §4).
     *
     * `$pastJokers` dit qui a déjà tenu un joker. Le cercle n'en donne qu'un par
     * joueur et par tour de cercle ; au-delà, un joueur le reprend, et cette
     * reprise se déclare comme la revanche — l'un et l'autre naissent du même
     * catalogue trop long, et ni l'un ni l'autre ne passe en silence.
     *
     * @param list<string>                $playerIds     les joueurs, dans leur ordre d'arrivée
     * @param array<string, list<string>> $pastOpponents joueur => adversaires déjà rencontrés dans la partie
     * @param list<string>                $pastJokers    un nom par joker déjà tenu, répétitions comprises
     */
    public static function round(array $playerIds, int $index, array $pastOpponents = [], array $pastJokers = [], ?JokerDraw $draw = null): Pairing
    {
        if ($index < 0) {
            throw new InvalidPairingInput(\sprintf('Le rang d\'un tour se compte à partir de zéro : %d tombe avant le premier.', $index));
        }

        $rounds = self::of($playerIds);

        if ([] === $rounds) {
            throw new InvalidPairingInput(\sprintf('Il faut au moins deux joueurs pour tirer un tour du cercle, et il y en a %d.', \count($playerIds)));
        }

        $round = self::appointing($rounds[$index % \count($rounds)], $playerIds, $pastJokers, $pastOpponents, $draw);

        return self::declaring($round, $pastOpponents, $pastJokers);
    }

    /**
     * La place vide pourvue : le joueur seul reçoit en face de lui un joueur de
     * la partie, nommé par `JokerAppointment` (#135). Un tour à effectif pair
     * passe ici sans rien changer.
     *
     * @param list<string>                $field
     * @param list<string>                $pastJokers
     * @param array<string, list<string>> $pastOpponents
     */
    private static function appointing(Pairing $round, array $field, array $pastJokers, array $pastOpponents, ?JokerDraw $draw): Pairing
    {
        $duels = [];

        foreach ($round->duels as $duel) {
            if (null !== $duel->b) {
                $duels[] = $duel;

                continue;
            }

            $joker = JokerAppointment::name($duel->a, $field, $pastJokers, $pastOpponents, $draw);

            $duels[] = new PairedDuel($duel->a, $joker, $duel->position, $duel->relaxations, $joker);
        }

        return new Pairing($duels, $round->warnings);
    }

    /**
     * Le tour, avec ce qu'il a fallu relâcher pour le poser — et les phrases que
     * le commissaire lit avant de publier.
     *
     * @param array<string, list<string>> $pastOpponents
     * @param list<string>                $pastJokers
     */
    private static function declaring(Pairing $round, array $pastOpponents, array $pastJokers): Pairing
    {
        $duels = [];

        foreach ($round->duels as $duel) {
            $relaxation = self::relaxationOf($duel, $pastOpponents, $pastJokers);

            $duels[] = $relaxation instanceof Relaxation
                ? new PairedDuel($duel->a, $duel->b, $duel->position, [$relaxation], $duel->joker)
                : $duel;
        }

        // Les comptes se relisent sur les duels marqués plutôt que de se tenir
        // en chemin : `Pairing` sait déjà les faire, et une seule façon de
        // compter vaut mieux que deux qui doivent s'accorder.
        $counts = Pairing::countRelaxations($duels);
        $warnings = [];

        foreach (Relaxation::cases() as $relaxation) {
            if (isset($counts[$relaxation->value])) {
                $warnings[] = $relaxation->label($counts[$relaxation->value]);
            }
        }

        return new Pairing($duels, $warnings);
    }

    /**
     * Ce qu'il a fallu relâcher pour ce duel-ci, s'il a fallu relâcher quelque
     * chose : une paire qui revient, ou un joueur qui tient le joker une
     * deuxième fois. Un duel joker ne porte pas la revanche : c'est la
     * nomination qui préfère un adversaire neuf au joueur seul, et elle le
     * déclare par le seul cran qui la concerne (#135).
     *
     * @param array<string, list<string>> $pastOpponents
     * @param list<string>                $pastJokers
     */
    private static function relaxationOf(PairedDuel $duel, array $pastOpponents, array $pastJokers): ?Relaxation
    {
        if ($duel->isJoker()) {
            return \in_array($duel->joker, $pastJokers, true) ? Relaxation::RepeatedJoker : null;
        }

        return \in_array($duel->b, $pastOpponents[$duel->a] ?? [], true) ? Relaxation::Rematch : null;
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
