<?php

declare(strict_types=1);

namespace App\Module\Teams\Domain;

/**
 * Combien d'équipes former, pour un effectif et une taille choisie (#137).
 *
 * L'organisateur règle la **taille** d'une équipe — « on joue à quatre par
 * équipe » —, et leur nombre s'en déduit de l'effectif du moment. Quand ça ne
 * tombe pas juste, une équipe compte moins de joueurs que les autres ; c'est
 * le commissaire qui répartit, joueur par joueur, et non un algorithme.
 *
 * Deux règles se croisent, et la plus contraignante gagne :
 *
 * 1. la taille vise `ceil(effectif / taille)` équipes ;
 * 2. **une équipe compte au moins deux joueurs**, donc il ne s'en forme jamais
 *    plus que la moitié de l'effectif.
 *
 * Sous {@see self::MINIMUM_PLAYERS} joueurs, rien ne se forme : la phase du
 * dimanche ne se joue pas.
 *
 * Le calcul vit en domaine pur parce qu'il n'a besoin d'aucune base : deux
 * nombres entrent, un nombre sort.
 */
final class TeamFormation
{
    /**
     * Sous cet effectif, la phase du dimanche ne se joue pas. Le seuil était
     * de cinq (#137) ; l'organisateur l'a ramené à quatre le 1er octobre 2026
     * (#233) : quatre joueurs font deux équipes de deux, et un match.
     */
    public const int MINIMUM_PLAYERS = 4;

    /** Une équipe de un joueur n'en est pas une. */
    public const int MINIMUM_SIZE = 2;

    /** Un round robin veut deux camps : une équipe seule n'affronte personne. */
    public const int MINIMUM_TEAMS = 2;

    private function __construct()
    {
    }

    /**
     * Le nombre d'équipes que cette taille donne, ou zéro sous le seuil.
     */
    public static function teamsFor(int $players, int $size): int
    {
        $most = self::mostTeams($players);

        if (0 === $most) {
            return 0;
        }

        $wanted = (int) \ceil($players / \max($size, self::MINIMUM_SIZE));

        return \min(\max($wanted, self::MINIMUM_TEAMS), $most);
    }

    /**
     * Le plus grand nombre d'équipes que cet effectif peut remplir à deux, ou
     * zéro sous le seuil.
     *
     * C'est la borne que la pose fait respecter : au-delà, une équipe au moins
     * resterait à un seul joueur.
     */
    public static function mostTeams(int $players): int
    {
        if ($players < self::MINIMUM_PLAYERS) {
            return 0;
        }

        return \intdiv($players, self::MINIMUM_SIZE);
    }

    /**
     * La taille demandée, ramenée entre le minimum et la plus grande qui
     * laisse encore deux équipes.
     *
     * Le commissaire demande ce qu'il veut — une valeur de configuration qui
     * ne tient pas dans la salle, une adresse tapée à la main —, et ce qui en
     * ressort est toujours une taille que l'effectif porte. Sous le seuil,
     * elle ne veut plus rien dire et vaut le minimum.
     */
    public static function clampSize(int $players, int $wanted): int
    {
        $largest = self::largestSize($players);

        if (0 === $largest) {
            return self::MINIMUM_SIZE;
        }

        return \min(\max($wanted, self::MINIMUM_SIZE), $largest);
    }

    /**
     * Les tailles que le desk propose, du minimum à la plus grande.
     *
     * Jamais vide, même sous le seuil : l'écran n'y montre alors aucun
     * sélecteur, et une liste vide y serait un cas de plus à traiter pour rien.
     *
     * @return list<int>
     */
    public static function sizeChoices(int $players): array
    {
        return \range(self::MINIMUM_SIZE, \max(self::MINIMUM_SIZE, self::largestSize($players)));
    }

    /**
     * La plus grande taille qu'on puisse proposer au commissaire, ou zéro sous
     * le seuil.
     *
     * Celle qui laisse encore **deux** équipes, c'est-à-dire la moitié de
     * l'effectif arrondie au-dessus : à sept joueurs, des équipes de quatre en
     * font deux, de quatre et de trois. Au-delà, il ne resterait qu'une
     * équipe, qui n'aurait personne à affronter.
     */
    public static function largestSize(int $players): int
    {
        if ($players < self::MINIMUM_PLAYERS) {
            return 0;
        }

        return (int) \ceil($players / self::MINIMUM_TEAMS);
    }
}
