<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

use App\Module\Core\Entity\Participant;
use App\Module\Duels\Entity\Duel;

/**
 * Le duel qui prend l'écran du joueur (MVP-16,
 * doc/04-flow-utilisateurs.md §3.2).
 *
 * Un joueur a plus d'un duel à son nom dès le deuxième tour, et il peut en
 * avoir deux ouverts à la fois quand les vagues se chevauchent
 * (doc/03-flow-partie.md §4). L'écran n'en montre qu'un, et l'ordre est celui
 * du week-end plutôt que celui de la base :
 *
 * 1. **celui qui se joue** — le joueur est debout à la table, rien ne passe
 *    devant ;
 * 2. **celui qui est annoncé** — « ton duel commence, passage 3 » ;
 * 3. **le dernier verdict** — il reste affiché tant que le tour suivant n'est
 *    pas publié.
 *
 * À état égal, le tour le plus récent gagne — et à tour égal, **son** duel passe
 * devant celui qu'il tient en joker : le joueur nommé joker en joue deux ce
 * tour-là, et seul le sien compte pour lui (#135).
 *
 * La règle ne lit que des duels déjà chargés : elle se vérifie sans base.
 */
final class DuelFocus
{
    private function __construct()
    {
    }

    /**
     * @param list<Duel>  $duels  les duels d'un joueur, dans n'importe quel ordre
     * @param Participant $viewer celui qui regarde : c'est de lui que dépend
     *                            lequel de ses deux duels du tour passe devant
     */
    public static function of(array $duels, Participant $viewer): ?Duel
    {
        $chosen = null;

        foreach ($duels as $duel) {
            if (!$chosen instanceof Duel || self::comes($duel, $chosen, $viewer)) {
                $chosen = $duel;
            }
        }

        return $chosen;
    }

    /** Ce duel-ci passe-t-il devant celui qu'on tenait ? */
    private static function comes(Duel $duel, Duel $chosen, Participant $viewer): bool
    {
        return self::key($duel, $viewer) < self::key($chosen, $viewer);
    }

    /**
     * La clé de tri d'un duel pour celui qui le regarde, du critère le plus
     * fort au plus faible.
     *
     * @return array{int, int, int}
     */
    private static function key(Duel $duel, Participant $viewer): array
    {
        return [
            self::rank($duel->getStatus()),
            // Le tour le plus récent d'abord : la comparaison est croissante,
            // donc c'est son opposé qui trie.
            -$duel->getRound()->getNumber(),
            // Celui qu'il tient en joker ne compte pas pour lui : à tour égal,
            // il passe derrière le sien (#135).
            $duel->holdsJoker($viewer) ? 1 : 0,
        ];
    }

    private static function rank(DuelStatus $status): int
    {
        return match ($status) {
            DuelStatus::Running => 0,
            DuelStatus::Announced => 1,
            DuelStatus::Settled => 2,
            // Un duel annulé n'a rien à dire au joueur : il attend celui qu'on
            // rejoue (MVP-19). Le dépôt l'écarte avant même d'arriver ici.
            DuelStatus::Cancelled => 3,
        };
    }
}
