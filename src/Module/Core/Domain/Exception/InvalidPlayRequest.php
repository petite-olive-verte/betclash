<?php

declare(strict_types=1);

namespace App\Module\Core\Domain\Exception;

/**
 * Un refus opposé à une demande pour jouer, ou à la réponse du greffier
 * (#264) : un joueur joue déjà, un forfait ne revient pas par ce chemin, une
 * partie finie n'apparie plus personne.
 *
 * Le message est écrit pour être montré tel quel, au desk comme au
 * téléphone.
 */
final class InvalidPlayRequest extends \DomainException
{
}
