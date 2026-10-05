<?php

declare(strict_types=1);

namespace App\Module\Core\Domain\Exception;

/**
 * La partie ne se supprime pas (#253, ADR-051) : elle a été lancée, ou elle
 * est déjà archivée. Le message est destiné à l'organisateur, tel quel.
 */
final class InvalidDiscard extends \DomainException
{
}
