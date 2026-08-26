<?php

declare(strict_types=1);

namespace App\Module\Core\Domain\Exception;

/**
 * Quelqu'un est déjà entré dans la partie sous ce pseudo. Le MVP n'a pas de
 * code de reprise (doc/13-tickets.md §1) : on invite à en choisir un autre.
 */
final class NicknameAlreadyTaken extends \DomainException
{
}
