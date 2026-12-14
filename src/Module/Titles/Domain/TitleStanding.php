<?php

declare(strict_types=1);

namespace App\Module\Titles\Domain;

/**
 * Une ligne du classement figé d'un titre (MVP-24,
 * doc/03-flow-partie.md §8 « fige `standings` »).
 *
 * Une **forme unique** pour tous les titres, là où les classements
 * d'origine en ont quatre : le mur n'a alors qu'une branche de gabarit, et il
 * n'a pas à savoir si la ligne qu'il rend désigne un joueur ou une équipe.
 * `detail` porte ce qui distingue chaque titre — des points, un net en jetons,
 * ou les quatre rangs du champion absolu.
 *
 * Elle est figée au calcul et jamais recalculée à l'affichage : le classement
 * décerné doit rester celui de l'instant où il a été décerné.
 *
 * Des titres ont leur écran (#227, #281), et la ligne porte ce qu'il montre
 * en plus : `members` et `record` pour une équipe, `game` pour un créateur,
 * `slogan` pour le meilleur slogan, `teamName` pour le gagnant des gagnants. Ils
 * sont figés avec le reste, et vides pour les autres titres comme pour les
 * lignes calculées avant #227.
 *
 * Le champion absolu a son tableau (#256) : `breakdown` porte une case par
 * trophée — la place qui entre dans la somme, le score qui l'explique, et
 * `absent` quand le joueur manque à ce classement et reçoit la place
 * attribuée —, `total` la somme des places. Figés eux aussi : le tableau dit
 * d'où vient le titre à l'instant où il a été décerné.
 *
 * @phpstan-type StandingMember array{name: string, avatar: string, captain: bool}
 * @phpstan-type StandingCell array{trophy: string, rank: int, score: string|null, absent: bool}
 * @phpstan-type StandingRow array{
 *     rank: int,
 *     name: string,
 *     detail: string,
 *     participantId: string|null,
 *     teamId: string|null,
 *     avatar: string|null,
 *     members?: list<StandingMember>,
 *     record?: string|null,
 *     game?: string|null,
 *     breakdown?: list<StandingCell>,
 *     total?: int|null,
 *     slogan?: string|null,
 *     teamName?: string|null,
 * }
 */
final readonly class TitleStanding
{
    /**
     * @param list<StandingMember> $members   les joueurs d'une équipe, capitaine en tête
     * @param string|null          $record    ce qu'une équipe a gagné, en toutes lettres
     * @param string|null          $game      le jeu qu'un créateur a apporté
     * @param list<StandingCell>   $breakdown les quatre cases du champion absolu, dans l'ordre des trophées
     * @param int|null             $total     la somme des places du champion absolu
     * @param string|null          $slogan    le slogan d'une équipe, au meilleur slogan (#281)
     * @param string|null          $teamName  l'équipe d'un joueur, au gagnant des gagnants (#281)
     */
    public function __construct(
        public int $rank,
        public string $name,
        public string $detail,
        public ?string $participantId = null,
        public ?string $teamId = null,
        public ?string $avatar = null,
        public array $members = [],
        public ?string $record = null,
        public ?string $game = null,
        public array $breakdown = [],
        public ?int $total = null,
        public ?string $slogan = null,
        public ?string $teamName = null,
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
            'members' => $this->members,
            'record' => $this->record,
            'game' => $this->game,
            'breakdown' => $this->breakdown,
            'total' => $this->total,
            'slogan' => $this->slogan,
            'teamName' => $this->teamName,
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
            $row['members'] ?? [],
            $row['record'] ?? null,
            $row['game'] ?? null,
            $row['breakdown'] ?? [],
            $row['total'] ?? null,
            $row['slogan'] ?? null,
            $row['teamName'] ?? null,
        );
    }
}
