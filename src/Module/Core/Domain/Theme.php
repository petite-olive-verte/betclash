<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

/**
 * Les deux modes d'affichage (#139). C'est la valeur que les gabarits posent
 * sur `<body>`, et que la palette claire des tokens attend sous
 * `data-theme="light"`.
 *
 * Il n'y a pas de troisième cas ici : « l'heure de la partie » n'est pas un
 * mode, c'est l'absence de choix. Elle se dit par un `null` — dans le cookie du
 * téléphone comme dans la colonne du mur.
 */
enum Theme: string
{
    case Light = 'light';
    case Dark = 'dark';

    /**
     * Le choix tel qu'un formulaire l'envoie : une valeur vide veut dire
     * « l'heure de la partie », et toute autre valeur inconnue est une faute
     * qu'on refuse plutôt que de la traduire en silence par le défaut.
     */
    public static function chosen(string $value): ?self
    {
        return '' === $value ? null : self::from($value);
    }
}
