<?php

declare(strict_types=1);

namespace App\Module\Duels\Contract;

use App\Module\Core\Entity\Event;
use Symfony\Component\Uid\Uuid;

/**
 * Le duel que Duels propose au mur (MVP-18, doc/01-architecture.md §3.4).
 *
 * L'écran maître ne choisit pas : il demande « lequel projeter, sachant que
 * le commissaire a épinglé celui-ci », et Duels répond. La règle d'élection —
 * en cours d'abord, l'exempt et l'annulé jamais, un ordre total pour que le
 * mur ne clignote pas — vit dans le domaine, où elle se vérifie sans base.
 */
interface ProjectedDuelReaderInterface
{
    /**
     * @param ?Uuid $pinned le duel épinglé depuis le desk, s'il y en a un
     *
     * @return ?ProjectedDuel `null` quand aucun duel n'est projetable
     */
    public function projected(Event $event, ?Uuid $pinned): ?ProjectedDuel;
}
