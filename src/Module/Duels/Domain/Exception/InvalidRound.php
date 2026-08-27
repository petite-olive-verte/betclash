<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain\Exception;

/**
 * Un tour qu'on ne peut ni générer ni publier : plus de tour au programme,
 * pas assez de joueurs, catalogue vide, tour déjà publié.
 *
 * Son message est écrit pour être montré tel quel au commissaire.
 */
final class InvalidRound extends \DomainException
{
}
