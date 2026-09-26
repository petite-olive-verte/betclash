<?php

declare(strict_types=1);

namespace App\Module\Titles\Domain;

/**
 * Une ligne du classement figé d'un titre (MVP-24,
 * doc/03-flow-partie.md §8 « fige `standings` »).
 *
 * Une **forme unique** pour les cinq titres, là où les quatre classements
 * d'origine en ont quatre : le mur n'a alors qu'une branche de gabarit, et il
 * n'a pas à savoir si la ligne qu'il rend désigne un joueur ou une équipe.
 * `detail` porte ce qui distingue chaque titre — des points, un net en jetons,
 * ou les quatre rangs du champion absolu.
 *
 * Elle est figée au calcul et jamais recalculée à l'affichage : le classement
 * décerné doit rester celui de l'instant où il a été décerné.
 *
 * @phpstan-type StandingRow array{
 *     rank: int,
 *     name: string,
 *     detail: string,
 *     participantId: string|null,
 *     teamId: string|null,
 *     avatar: string|null,
 * }
 */
final readonly class TitleStanding
{
    public function __construct(
        public int $rank,
        public string $name,
        public string $detail,
        public ?string $participantId = null,
        public ?string $teamId = null,
        public ?string $avatar = null,
    ) {
    }

    /**
     * @return StandingRow
     */
    public function toArray(): array
    {
        return [
            'rank' => $this->rank,
            'name' => $this->name,
            'detail' => $this->detail,
            'participantId' => $this->participantId,
            'teamId' => $this->teamId,
            'avatar' => $this->avatar,
        ];
    }

    /**
     * @param StandingRow $row
     */
    public static function fromArray(array $row): self
    {
        return new self(
            $row['rank'],
            $row['name'],
            $row['detail'],
            $row['participantId'],
            $row['teamId'],
            $row['avatar'],
        );
    }
}
