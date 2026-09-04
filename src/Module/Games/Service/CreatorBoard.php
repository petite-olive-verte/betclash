<?php

declare(strict_types=1);

namespace App\Module\Games\Service;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Games\Contract\CreatorRankingReaderInterface;
use App\Module\Games\Contract\RankedCreator;
use App\Module\Games\Domain\CreatorRanking;
use App\Module\Games\Domain\CreatorRow;
use App\Module\Games\Repository\VoteRepository;
use Symfony\Component\Uid\Uuid;

/**
 * Le classement des créateurs, des bulletins à l'écran (MVP-23).
 *
 * Il se calcule à la volée, sans table d'instantané, et ne compte que les
 * scrutins **dépouillés** — le classement des parieurs a le même régime, et
 * un scrutin ouvert deviendrait sinon un compteur de votes en direct
 * (doc/11-decisions.md ADR-016). Les pseudos sont relus d'un coup, sans
 * filtre d'état : un forfait garde le jeu qu'il a apporté.
 *
 * Le rangement, lui, est pur et testé sans base (`Domain\CreatorRanking`).
 */
final readonly class CreatorBoard implements CreatorRankingReaderInterface
{
    public function __construct(
        private VoteRepository $votes,
        private ParticipantRepository $participants,
    ) {
    }

    public function creators(Event $event): array
    {
        $rows = CreatorRanking::of($this->votes->pointsBySponsor($event));
        $sponsors = $this->sponsorsById($rows);
        $ranked = [];

        foreach ($rows as $row) {
            $sponsor = $sponsors[$row->participantId] ?? null;

            if (!$sponsor instanceof Participant) {
                continue;
            }

            $ranked[] = new RankedCreator(
                $row->participantId,
                $sponsor->getNickname(),
                $sponsor->getAvatar(),
                $row->rank,
                $row->points,
            );
        }

        return $ranked;
    }

    /**
     * @param list<CreatorRow> $rows
     *
     * @return array<string, Participant>
     */
    private function sponsorsById(array $rows): array
    {
        if ([] === $rows) {
            return [];
        }

        $sponsors = [];

        foreach ($this->participants->findBy(['id' => \array_map(
            static fn (CreatorRow $row): Uuid => Uuid::fromString($row->participantId),
            $rows,
        )]) as $participant) {
            $sponsors[$participant->getId()->toRfc4122()] = $participant;
        }

        return $sponsors;
    }
}
