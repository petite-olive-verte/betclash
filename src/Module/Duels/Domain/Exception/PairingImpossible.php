<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain\Exception;

/**
 * Même toutes contraintes relâchées, aucun appariement ne tient : plus de
 * terrains que de jeux, ou le retour arrière a épuisé son budget
 * (doc/08-appariement-suisse.md §3). L'erreur est explicite plutôt que
 * silencieuse — le commissaire doit pouvoir corriger le catalogue.
 */
final class PairingImpossible extends \RuntimeException
{
}
