<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

use App\Module\Games\Contract\CatalogueEntry;

/**
 * Le tour tel que le desk le lit avant de le publier
 * (artboard « Desk · Générer le tour ») : son jeu, l'appariement, plus de quoi
 * l'écrire en français — les pseudos que le domaine pur ne connaît que par leurs
 * identifiants.
 *
 * Le jeu est celui du **tour** (#99), et un jeu ne donne qu'un tour (#133) : il
 * n'y a donc plus de rang à annoncer, « tour 1 sur 1 » n'apprenant rien. Il
 * voyage tel que le catalogue le rend — son identifiant et son nom ne se
 * séparent jamais, et `Games` laisse lire ce contrat (doc/01-architecture.md
 * §3.4).
 *
 * Rien de tout cela n'est en base : un aperçu qu'on ne publie pas ne laisse
 * aucune trace. Il vit dans la session du desk, entre les deux gestes.
 */
final readonly class RoundPreview
{
    /**
     * @param array<string, string> $nicknames participant => pseudo
     */
    public function __construct(
        public int $number,
        public CatalogueEntry $game,
        public Pairing $pairing,
        public array $nicknames = [],
    ) {
    }

    /** Le pseudo d'un joueur, ou son identifiant si la partie a changé sous nos pieds. */
    public function nicknameOf(?string $participantId): string
    {
        // Plus aucun duel n'a de camp nul depuis #135 : la place vide est
        // pourvue avant que l'aperçu la voie. Le tiret reste pour ne pas
        // imprimer « null » si jamais elle revenait.
        if (null === $participantId) {
            return '—';
        }

        return $this->nicknames[$participantId] ?? $participantId;
    }
}
