<?php

declare(strict_types=1);

namespace App\Module\Titles\Domain;

/**
 * La vie d'un titre (doc/02-base-de-donnees.md §titre) : posé à l'ouverture de
 * la cérémonie, calculé dans la foulée, puis révélé par le commissaire.
 *
 * `pending` ne dure que le temps d'une transaction — les cinq lignes naissent
 * et se calculent d'un geste. Il existe quand même : une ligne posée sans son
 * classement est un état qu'on doit pouvoir nommer si le calcul échoue.
 */
enum TitleStatus: string
{
    case Pending = 'pending';
    case Computed = 'computed';
    case Revealed = 'revealed';
}
