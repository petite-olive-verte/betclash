<?php

declare(strict_types=1);

namespace App\Module\Organizer\Domain;

/**
 * Ce que l'organisateur choisit pour ses pages web : clair, sombre, ou
 * « auto ».
 *
 * Ce n'est pas le `Theme` de la salle. Là-bas, ne rien choisir veut dire
 * « l'heure de la partie », pour que trente téléphones basculent ensemble ;
 * ici il n'y a parfois pas encore de partie, et « auto » suit le réglage de
 * l'appareil. Les deux choix vivent donc dans deux cookies.
 */
enum Appearance: string
{
    case Light = 'light';
    case Dark = 'dark';
    case Auto = 'auto';

    /** Le cookie, lu par les gabarits `organizer/_app` et `organizer/_public`. */
    public const string COOKIE = 'bc_organizer_theme';

    public const string LIFETIME = '+1 year';
}
