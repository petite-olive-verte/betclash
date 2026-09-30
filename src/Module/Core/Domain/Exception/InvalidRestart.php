<?php

declare(strict_types=1);

namespace App\Module\Core\Domain\Exception;

/**
 * Un refus opposé à la relance d'une partie (#147) : une partie qui n'a pas
 * commencé n'a rien à rejouer, une partie archivée ne se relance plus.
 *
 * Le message est écrit pour être montré tel quel au commissaire, debout dans
 * la salle, comme celui d'`InvalidPhase`.
 */
final class InvalidRestart extends \DomainException
{
}
