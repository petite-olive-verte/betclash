<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain\Exception;

/**
 * Même la revanche relâchée, aucun appariement ne tient : le retour arrière a
 * épuisé son budget (doc/08-appariement-suisse.md §3). L'erreur est explicite
 * plutôt que silencieuse — le commissaire doit pouvoir la lire au desk.
 */
final class PairingImpossible extends \RuntimeException
{
}
