<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Duels\Contract\RankingReaderInterface;
use App\Module\Teams\Contract\DraftReaderInterface;
use App\Module\Teams\Contract\DraftTurn;
use App\Module\Teams\Domain\Exception\InvalidTeam;
use App\Module\Teams\Domain\SnakeDraft;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Repository\TeamMemberRepository;
use App\Module\Teams\Repository\TeamRepository;
use App\Module\Teams\Repository\TeamRoundRepository;

/**
 * Le draft des capitaines sur les téléphones (#193, artboard « Joueur · Draft
 * capitaine »).
 *
 * Le commissaire nomme les capitaines sur le desk, comme avant. Le draft
 * ouvre la phase des matchs d'équipe (ADR-047) : tant qu'aucun tour d'équipes
 * n'y est publié, chaque capitaine choisit à son tour, dans l'ordre du
 * serpent (`SnakeDraft`), parmi les joueurs libres rangés par classement. Le
 * commissaire garde la main : son affectation manuelle (`ComposeTeams`) reste,
 * et un joueur qu'il place compte comme un choix.
 */
final readonly class CaptainDraft implements DraftReaderInterface
{
    public function __construct(
        private TeamRepository $teams,
        private TeamMemberRepository $members,
        private ParticipantRepository $participants,
        private RankingReaderInterface $rankings,
        private ComposeTeams $compose,
        private TeamRoundRepository $rounds,
    ) {
    }

    /**
     * Le draft se tient en tête de la phase des matchs d'équipe : il est
     * ouvert dès qu'elle est active, et le premier tour publié le ferme.
     *
     * Une équipe nommée le ferme aussi (#283) : elle n'a pas de capitaine pour
     * choisir à son tour, et le serpentin compte un capitaine par équipe. Ses
     * joueurs se placent au desk, comme ceux des autres.
     */
    public function isOpen(Event $event): bool
    {
        if (PhaseKind::TeamMatches !== $event->getActivePhase()?->getKind() || 0 !== $this->rounds->lastNumber($event)) {
            return false;
        }

        foreach ($this->teams->ofEvent($event) as $team) {
            if (null === $team->getCaptainId()) {
                return false;
            }
        }

        return true;
    }

    public function turn(Event $event): ?DraftTurn
    {
        if (!$this->isOpen($event)) {
            return null;
        }

        $teams = $this->teams->ofEvent($event);

        if ([] === $teams || [] === $this->free($event)) {
            return null;
        }

        $sizes = $this->sizes($event, $teams);
        $seed = SnakeDraft::nextSeed($sizes, $this->maxSize($event, $teams));

        if (null === $seed) {
            return null;
        }

        $team = $this->bySeed($teams, $seed);

        return new DraftTurn(
            $team->getId()->toRfc4122(),
            $team->getName(),
            $team->getCaptainId(),
            SnakeDraft::pickNumber($sizes),
            \count($this->participants->players($event)) - \count($teams),
        );
    }

    /**
     * Les joueurs encore libres, du mieux au moins bien classé ; ceux qui
     * n'ont pas de classement ferment la liste.
     *
     * @return list<array{player: Participant, rank: ?int, points: ?int}>
     */
    public function free(Event $event): array
    {
        $placed = $this->members->byParticipant($event);
        $standings = [];

        foreach ($this->rankings->individual($event) as $row) {
            $standings[$row->participantId] = $row;
        }

        $free = [];

        foreach ($this->participants->players($event) as $player) {
            $id = $player->getId()->toRfc4122();

            if (!isset($placed[$id])) {
                $row = $standings[$id] ?? null;
                $free[] = ['player' => $player, 'rank' => $row?->rank, 'points' => $row?->points];
            }
        }

        \usort($free, static fn (array $a, array $b): int => ($a['rank'] ?? \PHP_INT_MAX) <=> ($b['rank'] ?? \PHP_INT_MAX));

        return $free;
    }

    /**
     * Le capitaine dont c'est le tour prend ce joueur libre.
     *
     * @throws InvalidTeam si ce n'est pas son tour, ou si le joueur n'est plus libre
     */
    public function pick(Event $event, Participant $captain, Participant $player): void
    {
        $turn = $this->turn($event);

        if (null === $turn) {
            throw new InvalidTeam('Le draft n\'est pas ouvert.');
        }

        if (!$turn->isFor($captain->getId()->toRfc4122())) {
            throw new InvalidTeam(\sprintf('Ce n\'est pas ton tour : %s choisit.', $turn->teamName));
        }

        $free = \array_filter(
            $this->free($event),
            static fn (array $entry): bool => $entry['player']->getId()->equals($player->getId()),
        );

        if ([] === $free) {
            throw new InvalidTeam(\sprintf('%s n\'est plus libre.', $player->getNickname()));
        }

        foreach ($this->teams->ofEvent($event) as $team) {
            if ($team->getId()->toRfc4122() === $turn->teamId) {
                $this->compose->assign($event, $player, $team);

                return;
            }
        }
    }

    /**
     * @param list<Team> $teams
     *
     * @return array<int, int> rang du capitaine => joueurs de l'équipe
     */
    private function sizes(Event $event, array $teams): array
    {
        $byTeam = $this->members->byTeam($event);
        $sizes = [];

        foreach ($teams as $team) {
            $sizes[$team->getSeed()] = \count($byTeam[$team->getId()->toRfc4122()] ?? []);
        }

        return $sizes;
    }

    /**
     * La taille d'une équipe pleine : les joueurs répartis au plus juste.
     *
     * @param list<Team> $teams
     */
    private function maxSize(Event $event, array $teams): int
    {
        return (int) \ceil(\count($this->participants->players($event)) / \count($teams));
    }

    /**
     * @param list<Team> $teams
     */
    private function bySeed(array $teams, int $seed): Team
    {
        foreach ($teams as $team) {
            if ($seed === $team->getSeed()) {
                return $team;
            }
        }

        throw new \LogicException(\sprintf('Aucune équipe au rang %d.', $seed));
    }
}
