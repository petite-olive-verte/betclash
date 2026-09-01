<?php

declare(strict_types=1);

namespace App\Module\Betting\Contract;

use App\Module\Core\Entity\Event;

/**
 * Ce que Betting laisse lire de son classement des parieurs
 * (doc/01-architecture.md §3.4).
 *
 * La cible le confie à `Titles` (doc/01 §3.4, doc/06-paris-et-cotes.md §7,
 * doc/10-securite.md §2) ; le module n'existe pas dans le MVP, et le
 * classement vit donc auprès du livre de comptes dont il est la somme.
 */
interface BettorRankingReaderInterface
{
    /**
     * Du plus gagnant au plus perdant. **N'y figure que qui a parié** :
     * doc/03-flow-partie.md §8 traite l'absence d'un classement comme un cas
     * normal, réglé par un rang `dernier + 1` au moment des titres.
     *
     * @return list<RankedBettor>
     */
    public function bettors(Event $event): array;
}
