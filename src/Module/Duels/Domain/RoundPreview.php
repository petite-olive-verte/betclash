<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

use App\Module\Games\Contract\CatalogueEntry;

/**
 * Le tour tel que le desk le lit avant de le publier
 * (artboard « Desk · Générer le tour ») : le jeu du round-robin en cours, le
 * rang de ce tour dedans, l'appariement, plus de quoi l'écrire en français — les
 * pseudos que le domaine pur ne connaît que par leurs identifiants.
 *
 * Le jeu est celui du **tour** (#99), et le même d'un tour au suivant tant que
 * son round-robin dure (#123). Il voyage tel que le catalogue le rend — son
 * identifiant et son nom ne se séparent jamais, et `Games` laisse lire ce
 * contrat (doc/01-architecture.md §3.4).
 *
 * Rien de tout cela n'est en base : un aperçu qu'on ne publie pas ne laisse
 * aucune trace. Il vit dans la session du desk, entre les deux gestes.
 */
final readonly class RoundPreview
{
    /**
     * `roundInGame` et `gameRounds` n'ont pas de défaut : « tour 1 sur 1 » serait
     * faux pour tout aperçu qui ne les nomme pas, et c'est cette phrase-là que
     * le commissaire lit avant de publier (#123).
     *
     * @param int                   $roundInGame le rang de ce tour dans le round-robin du jeu, à partir de 1
     * @param int                   $gameRounds  combien de tours ce round-robin compte
     * @param array<string, string> $nicknames   participant => pseudo
     */
    public function __construct(
        public int $number,
        public CatalogueEntry $game,
        public Pairing $pairing,
        public int $roundInGame,
        public int $gameRounds,
        public array $nicknames = [],
    ) {
    }

    /** Le pseudo d'un joueur, ou son identifiant si la partie a changé sous nos pieds. */
    public function nicknameOf(?string $participantId): string
    {
        if (null === $participantId) {
            return 'Joker';
        }

        return $this->nicknames[$participantId] ?? $participantId;
    }
}
