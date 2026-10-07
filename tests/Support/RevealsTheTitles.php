<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Module\Core\Entity\Event;
use App\Module\Titles\Contract\CeremonyReaderInterface;
use App\Module\Titles\Contract\DecoratedTitle;
use App\Module\Titles\Service\RevealNextTitle;

/**
 * Révéler les titres de la cérémonie dans la mise en place d'un test, comme
 * le commissaire depuis son onglet Cérémonie.
 *
 * Le titre visé se nomme par sa clé, jamais par sa position : l'ordre des
 * titres vient de `config/betclash.yaml`, et un test qui compterait jusqu'à
 * quatre casserait au premier titre déplacé.
 */
trait RevealsTheTitles
{
    /** Révèle les titres l'un après l'autre, jusqu'à celui-là compris. */
    protected static function revealUpTo(Event $event, string $key): void
    {
        $ceremony = self::getContainer()->get(CeremonyReaderInterface::class);
        $reveal = self::getContainer()->get(RevealNextTitle::class);

        do {
            $next = $ceremony->next($event);

            if (!$next instanceof DecoratedTitle) {
                throw new \LogicException(\sprintf('La cérémonie n\'a pas de titre « %s » à révéler.', $key));
            }

            $reveal($event, $next->position);
        } while ($next->key !== $key);
    }
}
