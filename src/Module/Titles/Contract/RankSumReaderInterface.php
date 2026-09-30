<?php

declare(strict_types=1);

namespace App\Module\Titles\Contract;

use App\Module\Core\Entity\Event;

/**
 * Le classement total, lu sur les classements tels qu'ils sont (#138).
 *
 * C'est le calcul du Champion absolu, et il n'y en a qu'un : la cérémonie le
 * fige à son ouverture, le desk le lit en cours de partie. Un second calcul
 * finirait par couronner au desk un autre joueur que sur le mur.
 */
interface RankSumReaderInterface
{
    /**
     * Du meilleur cumul au moins bon. Vide tant qu'aucun duel n'est réglé : la
     * population du titre est celle du classement des duels.
     *
     * @return list<RankedSum>
     */
    public function ranking(Event $event): array;
}
