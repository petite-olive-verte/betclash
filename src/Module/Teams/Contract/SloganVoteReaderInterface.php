<?php

declare(strict_types=1);

namespace App\Module\Teams\Contract;

use App\Module\Core\Entity\Event;

/**
 * Le vote du slogan (#280), pour le mur, le guide du desk et la cérémonie.
 */
interface SloganVoteReaderInterface
{
    /** `null` quand la partie n'a pas de vote du slogan. */
    public function board(Event $event): ?SloganBallotBoard;

    /**
     * Le dépouillement, du premier au dernier. Vide tant que personne n'a
     * voté, ou quand la partie n'a pas de vote du slogan.
     *
     * @return list<RankedSlogan>
     */
    public function ranking(Event $event): array;
}
