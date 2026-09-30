<?php

declare(strict_types=1);

namespace App\Module\Teams\Domain;

use App\Module\Teams\Entity\TeamMatch;
use Symfony\Component\Uid\Uuid;

/**
 * Le match d'équipe que la salle regarde (MVP-22).
 *
 * Un seul, et le même pour tout le monde : le mur le projette, et chaque
 * téléphone en tire sa carte — « ton match » pour les deux camps, « tu es
 * public : parie » pour les autres. Deux écrans, une règle, sans quoi ils
 * finiraient par ne pas parler du même match.
 *
 * Le mur peut être **accroché** à un match : c'est le verdict que le greffier
 * vient de confirmer, tenu jusqu'à « Match suivant » (ADR-030). L'accroche est
 * honorée tant que le match reste projetable ; un match annulé la laisse sans
 * effet, sans qu'on ait à la défaire. C'est la jumelle de l'épingle du duel.
 *
 * La règle ne lit que des matchs déjà chargés : elle se vérifie sans base.
 */
final class TeamMatchFocus
{
    private function __construct()
    {
    }

    /**
     * @param list<TeamMatch> $matches les matchs de la phase, dans n'importe quel ordre
     * @param ?Uuid           $focused le match auquel le mur est accroché, s'il l'est
     */
    public static function of(array $matches, ?Uuid $focused): ?TeamMatch
    {
        $chosen = null;

        foreach ($matches as $match) {
            if (TeamMatchStatus::Cancelled === $match->getStatus()) {
                continue;
            }

            if (null !== $focused && $match->getId()->equals($focused)) {
                return $match;
            }

            if (!$chosen instanceof TeamMatch || self::key($match) < self::key($chosen)) {
                $chosen = $match;
            }
        }

        return $chosen;
    }

    /**
     * La clé de tri d'un match, du critère le plus fort au plus faible :
     * l'état, puis l'ordre de passage.
     *
     * Le second terme change de sens avec l'état, et c'est voulu : « le
     * prochain à jouer » et « le dernier joué » sont les deux bouts du même
     * ordre. Tant qu'il reste à jouer, la salle attend le match suivant ;
     * quand tout est joué, elle reste sur le dernier verdict.
     *
     * L'identifiant ferme la clé : elle devient **totale**, et deux matchs
     * par ailleurs égaux ne se disputent pas le mur d'une republication à
     * l'autre.
     *
     * @return array{int, int, string}
     */
    private static function key(TeamMatch $match): array
    {
        $order = TeamMatchStatus::Settled === $match->getStatus()
            ? -$match->getNumber()
            : $match->getNumber();

        return [self::rank($match->getStatus()), $order, $match->getId()->toRfc4122()];
    }

    private static function rank(TeamMatchStatus $status): int
    {
        return match ($status) {
            TeamMatchStatus::Running => 0,
            TeamMatchStatus::Announced => 1,
            TeamMatchStatus::Settled => 2,
            // Écarté avant la clé : elle ne le voit jamais.
            TeamMatchStatus::Cancelled => 3,
        };
    }
}
