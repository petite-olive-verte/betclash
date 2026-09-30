<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

/**
 * Un instant où la salle change de mode, et ce qu'il amène (#139).
 *
 * L'instant est calculé par le serveur, dans le fuseau de la partie : c'est ce
 * qui fait que trente téléphones et le mur basculent ensemble, sans que
 * l'horloge d'un appareil n'entre en compte.
 */
final readonly class Switchover
{
    public function __construct(
        public \DateTimeImmutable $at,
        public Theme $brings,
    ) {
    }

    /**
     * La seule forme sous laquelle une bascule descend au navigateur : un
     * instant en millisecondes, et le mode qu'il amène. Elle vit ici plutôt que
     * chez l'appelant — c'est cette classe qui sait ce qu'elle porte.
     *
     * @return array{at: int, brings: string}
     */
    public function forScreen(): array
    {
        return [
            'at' => $this->at->getTimestamp() * 1000,
            'brings' => $this->brings->value,
        ];
    }
}
