<?php

declare(strict_types=1);

namespace App\Module\Core\Domain\Exception;

/**
 * Un geste refusé sur le programme : lancer une partie qui n'est pas prête,
 * rouvrir une phase close, passer à la suivante quand il n'y en a plus.
 *
 * Le message est écrit pour être montré tel quel au commissaire, debout dans
 * la salle (doc/03-flow-partie.md §2).
 */
final class InvalidPhase extends \DomainException
{
}
