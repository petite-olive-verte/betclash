<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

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
 * 3. **le joker** — il se joue, mais ne compte pour rien, autant le lui dire ;
 * 4. **le dernier verdict** — il reste affiché tant que le tour suivant n'est
 *    pas publié.
 *
 * À état égal, le tour le plus récent gagne.
 *
 * La règle ne lit que des duels déjà chargés : elle se vérifie sans base.
 */
final class DuelFocus
{
    private function __construct()
    {
    }

    /**
     * @param list<Duel> $duels les duels d'un joueur, dans n'importe quel ordre
     */
    public static function of(array $duels): ?Duel
    {
        $chosen = null;

        foreach ($duels as $duel) {
            if (!$chosen instanceof Duel || self::comes($duel, $chosen)) {
                $chosen = $duel;
            }
        }

        return $chosen;
    }

    /** Ce duel-ci passe-t-il devant celui qu'on tenait ? */
    private static function comes(Duel $duel, Duel $chosen): bool
    {
        $rank = self::rank($duel->getStatus());
        $held = self::rank($chosen->getStatus());

        if ($rank !== $held) {
            return $rank < $held;
        }

        return $duel->getRound()->getNumber() > $chosen->getRound()->getNumber();
    }

    private static function rank(DuelStatus $status): int
    {
        return match ($status) {
            DuelStatus::Running => 0,
            DuelStatus::Announced => 1,
            DuelStatus::Joker => 2,
            DuelStatus::Settled => 3,
            // Un duel annulé n'a rien à dire au joueur : il attend celui qu'on
            // rejoue (MVP-19). Le dépôt l'écarte avant même d'arriver ici.
            DuelStatus::Cancelled => 4,
        };
    }
}
