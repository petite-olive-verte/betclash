<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

/**
 * Le tour tel que le desk le lit avant de le publier
 * (artboard « Desk · Générer le tour ») : l'appariement, plus de quoi
 * l'écrire en français — les pseudos et les noms de jeux que le domaine pur
 * ne connaît que par leurs identifiants.
 *
 * Rien de tout cela n'est en base : un aperçu qu'on ne publie pas ne laisse
 * aucune trace. Il vit dans la session du desk, entre les deux gestes.
 */
final readonly class RoundPreview
{
    /**
     * @param array<string, string> $nicknames participant => pseudo
     * @param array<string, string> $gameNames jeu => nom
     */
    public function __construct(
        public int $number,
        public Pairing $pairing,
        public array $nicknames = [],
        public array $gameNames = [],
    ) {
    }

    /** Le pseudo d'un joueur, ou son identifiant si la partie a changé sous nos pieds. */
    public function nicknameOf(string $participantId): string
    {
        return $this->nicknames[$participantId] ?? $participantId;
    }

    public function gameNameOf(string $gameId): string
    {
        return $this->gameNames[$gameId] ?? $gameId;
    }

    /** « Terrain 2 » : ce que le greffier cherche des yeux dans la salle. */
    public static function tableLabel(int $table): string
    {
        return \sprintf('Terrain %d', $table);
    }
}
