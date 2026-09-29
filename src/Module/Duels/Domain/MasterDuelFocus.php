<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

use App\Module\Duels\Entity\Duel;
use Symfony\Component\Uid\Uuid;

/**
 * Le duel qui prend le mur (MVP-18, artboard « Maître · Duel en cours »).
 *
 * C'est la sœur de `DuelFocus`, et elle ne dit pas la même chose : celle-là
 * regarde les duels d'**un joueur**, celle-ci ceux de **la salle**. Deux
 * différences en découlent.
 *
 * D'abord les **exclusions**. Un joker a sa place sur le téléphone de celui
 * qui n'a rien à jouer — « pas de duel ce tour-ci » est une information pour
 * lui — mais rien à faire sur un mur : ni adversaire, ni score, ni marché, ni
 * cote. Un duel annulé n'a rien à projeter non plus. L'éligibilité est donc
 * dite en positif : annoncé, en cours, réglé.
 *
 * Ensuite l'**ordre total**. Un joueur a deux ou trois duels à son nom ; la
 * salle en a quinze dans le même état au même moment. Si la règle laissait
 * l'ordre de la base départager, le mur sauterait d'un duel à l'autre à
 * chaque republication. Trois départages successifs le figent : le tour le
 * plus récent, puis l'ordre de passage — les duels d'un tour s'enchaînent
 * (#99), donc le premier de la file est celui que la salle regarde, et c'est
 * déjà le tri de la grille — puis l'identifiant du duel, qui porte son heure
 * de création.
 *
 * Le desk peut **épingler** un duel depuis son onglet « Écran ». L'épingle
 * est respectée tant que le duel reste projetable ; sinon la règle élit à sa
 * place, sans qu'on ait à défaire l'épingle. C'est ce qui évite qu'un duel
 * annulé ou disparu laisse le mur sans rien.
 *
 * La règle ne lit que des duels déjà chargés : elle se vérifie sans base.
 */
final class MasterDuelFocus
{
    private function __construct()
    {
    }

    /**
     * @param list<Duel> $duels  les duels des tours publiés, dans n'importe quel ordre
     * @param ?Uuid      $pinned le duel que le desk a épinglé, s'il en a épinglé un
     */
    public static function of(array $duels, ?Uuid $pinned): ?Duel
    {
        $chosen = null;

        foreach ($duels as $duel) {
            if (!self::isProjectable($duel)) {
                continue;
            }

            if (null !== $pinned && $duel->getId()->equals($pinned)) {
                return $duel;
            }

            if (!$chosen instanceof Duel || self::comes($duel, $chosen)) {
                $chosen = $duel;
            }
        }

        return $chosen;
    }

    /**
     * Ce qu'un mur sait montrer : deux joueurs face à face, un score, un
     * marché. L'annulé n'en a aucun ; le duel joker, lui, en a autant qu'un
     * autre depuis #135.
     */
    private static function isProjectable(Duel $duel): bool
    {
        return \in_array($duel->getStatus(), [DuelStatus::Running, DuelStatus::Announced, DuelStatus::Settled], true);
    }

    /** Ce duel-ci passe-t-il devant celui qu'on tenait ? */
    private static function comes(Duel $duel, Duel $chosen): bool
    {
        return self::key($duel) < self::key($chosen);
    }

    /**
     * La clé de tri d'un duel, du critère le plus fort au plus faible. Elle
     * est totale : deux duels distincts n'ont jamais la même.
     *
     * @return array{int, int, int, string}
     */
    private static function key(Duel $duel): array
    {
        return [
            self::rank($duel->getStatus()),
            // Le tour le plus récent d'abord : la comparaison est croissante,
            // donc c'est son opposé qui trie.
            -$duel->getRound()->getNumber(),
            // L'annulé est écarté plus haut : les duels qui arrivent ici ont
            // tous leur rang dans la file.
            $duel->getPosition() ?? \PHP_INT_MAX,
            $duel->getId()->toRfc4122(),
        ];
    }

    private static function rank(DuelStatus $status): int
    {
        return match ($status) {
            DuelStatus::Running => 0,
            DuelStatus::Announced => 1,
            DuelStatus::Settled => 2,
            // Écartés par `isProjectable` : la clé ne les voit jamais.
            DuelStatus::Cancelled => 3,
        };
    }
}
