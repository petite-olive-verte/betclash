<?php

declare(strict_types=1);

namespace App\Module\Games\Contract;

use App\Module\Core\Entity\Event;

/**
 * Ce que Games laisse lire de son classement des créateurs
 * (doc/01-architecture.md §3.4, qui attribue nommément à Games les « votes
 * 3·2·1, classement créateurs »).
 *
 * La cible le confie à `Titles` (doc/03-flow-partie.md §8) ; le module
 * n'existe pas dans le MVP, et le classement vit donc auprès des bulletins
 * dont il est la somme — comme celui des parieurs vit auprès du livre de
 * comptes. MVP-24 (#25) lira ce contrat pour le titre `best_creator`.
 */
interface CreatorRankingReaderInterface
{
    /**
     * Du plus voté au moins voté. **N'y figure que qui a reçu une voix** :
     * doc/03-flow-partie.md §8 traite l'absence d'un classement comme un cas
     * normal, réglé par un rang `dernier + 1` au moment des titres.
     *
     * @return list<RankedCreator>
     */
    public function creators(Event $event): array;
}
