<?php

declare(strict_types=1);

namespace App\Module\Titles\Service;

use App\Module\Betting\Contract\BettorRankingReaderInterface;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Duels\Contract\RankingReaderInterface;
use App\Module\Games\Contract\CreatorRankingReaderInterface;
use App\Module\Teams\Contract\TeamReaderInterface;
use App\Module\Titles\Domain\RankSum;
use App\Module\Titles\Domain\TitleKey;
use App\Module\Titles\Domain\TitleStanding;
use App\Module\Titles\Entity\Title;
use App\Module\Titles\Event\TitleComputed;
use App\Module\Titles\Repository\TitleRepository;
use App\Shared\Config\BetclashConfig;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Calcule les cinq titres à l'ouverture de la cérémonie (MVP-24,
 * doc/03-flow-partie.md §8).
 *
 * Il ne recalcule rien lui-même : les quatre classements existent déjà et se
 * lisent par leurs contrats. Son travail est de les **figer** — un classement
 * décerné doit rester celui de l'instant où il l'a été, même si un score se
 * corrige après coup.
 *
 * **Rejouable** : rappelé, il réécrit les mêmes cinq lignes au lieu d'en créer
 * cinq autres. Rien ne le rappelle aujourd'hui ; c'est une propriété qu'on
 * tient, pas un recalcul qu'on promet.
 *
 * Le point 1 du §8 — « un marché ouvert à ce stade est annulé et remboursé » —
 * n'est pas repris ici : les marchés d'un duel ou d'un match sont déjà annulés
 * à la fermeture de **leur** phase par les écouteurs des modules concernés.
 */
final readonly class ComputeTitles
{
    /** Ce que le mur montre d'un titre, et donc tout ce qu'on en fige. */
    private const int PODIUM = 5;

    public function __construct(
        private RankingReaderInterface $duels,
        private TeamReaderInterface $teams,
        private BettorRankingReaderInterface $bettors,
        private CreatorRankingReaderInterface $creators,
        private ParticipantRepository $participants,
        private TitleRepository $titles,
        private BetclashConfig $config,
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(Event $event): void
    {
        $this->entityManager->wrapInTransaction(function () use ($event): void {
            $known = [];

            foreach ($this->titles->ofEvent($event) as $title) {
                $known[$title->getKey()->value] = $title;
            }

            $at = new \DateTimeImmutable();
            $position = 0;

            foreach ($this->config->titles as $key) {
                $titleKey = TitleKey::tryFrom($key);

                // Une clé que l'enum ne connaît pas n'a pas de règle : on ne
                // peut rien en décerner, et la cérémonie ne doit pas tomber
                // pour autant.
                if (!$titleKey instanceof TitleKey) {
                    continue;
                }

                ++$position;

                $title = $known[$key] ?? new Title($event, $titleKey, $position);
                // Le top 5, figé ici et non tronqué à l'affichage
                // (doc/03-flow-partie.md §8) : le mur montre un podium, et
                // conserver vingt-quatre lignes par titre gonflerait le jsonb
                // de ce que personne ne lira jamais.
                $standings = \array_slice($this->standings($event, $titleKey), 0, self::PODIUM);

                $title->record(
                    $standings,
                    $this->winnerParticipant($standings),
                    $this->winnerTeam($standings),
                    $at,
                );

                $this->entityManager->persist($title);
            }

            $this->entityManager->flush();
        });

        $this->bus->dispatch(new TitleComputed($event->getId()));
    }

    /**
     * @return list<TitleStanding>
     */
    private function standings(Event $event, TitleKey $key): array
    {
        return match ($key) {
            TitleKey::DuelChampion => $this->fromDuels($event),
            TitleKey::TeamChampion => $this->fromTeams($event),
            TitleKey::BestBettor => $this->fromBettors($event),
            TitleKey::BestCreator => $this->fromCreators($event),
            TitleKey::AbsoluteChampion => $this->fromRankSum($event),
        };
    }

    /**
     * @return list<TitleStanding>
     */
    private function fromDuels(Event $event): array
    {
        return \array_map(
            static fn ($row): TitleStanding => new TitleStanding(
                $row->rank,
                $row->nickname,
                \sprintf('%d point%s', $row->points, 1 === \abs($row->points) ? '' : 's'),
                $row->participantId,
                null,
                $row->avatar,
            ),
            $this->duels->individual($event),
        );
    }

    /**
     * @return list<TitleStanding>
     */
    private function fromTeams(Event $event): array
    {
        return \array_map(
            static fn ($row): TitleStanding => new TitleStanding(
                $row->rank,
                $row->name,
                \sprintf('%d point%s', $row->points, 1 === \abs($row->points) ? '' : 's'),
                null,
                $row->teamId,
            ),
            $this->teams->ranking($event),
        );
    }

    /**
     * @return list<TitleStanding>
     */
    private function fromBettors(Event $event): array
    {
        return \array_map(
            static fn ($row): TitleStanding => new TitleStanding(
                $row->rank,
                $row->nickname,
                \sprintf('%+d jeton%s', $row->net, 1 === \abs($row->net) ? '' : 's'),
                $row->participantId,
                null,
                $row->avatar,
            ),
            $this->bettors->bettors($event),
        );
    }

    /**
     * @return list<TitleStanding>
     */
    private function fromCreators(Event $event): array
    {
        return \array_map(
            static fn ($row): TitleStanding => new TitleStanding(
                $row->rank,
                $row->nickname,
                \sprintf('%d point%s de vote', $row->points, 1 === \abs($row->points) ? '' : 's'),
                $row->participantId,
                null,
                $row->avatar,
            ),
            $this->creators->creators($event),
        );
    }

    /**
     * Le champion absolu : la population est celle du classement individuel —
     * les joueurs — et les classements de personnes y sont projetés avant
     * d'être sommés. Le rang d'équipe, lui, reste celui de l'équipe (voir
     * `RankSum`).
     *
     * @return list<TitleStanding>
     */
    private function fromRankSum(Event $event): array
    {
        $individual = $this->duels->individual($event);

        if ([] === $individual) {
            return [];
        }

        $names = [];
        $avatars = [];
        $population = [];

        foreach ($individual as $row) {
            $id = $row->participantId;
            $population[] = $id;
            $names[$id] = $row->nickname;
            $avatars[$id] = $row->avatar;
        }

        $teamRanks = [];

        foreach ($this->teams->ranking($event) as $team) {
            foreach ($this->teams->membersOf($event, $team->teamId) as $member) {
                $teamRanks[$member->participantId] = $team->rank;
            }
        }

        return \array_map(
            static fn ($row): TitleStanding => new TitleStanding(
                $row->rank,
                $names[$row->participantId],
                \sprintf(
                    'somme %d · duels %d · équipe %d · paris %d · créateurs %d',
                    $row->total,
                    ...$row->ranks,
                ),
                $row->participantId,
                null,
                $avatars[$row->participantId],
            ),
            RankSum::of(
                $population,
                $this->ranksOf($individual),
                $teamRanks,
                $this->ranksOf($this->bettors->bettors($event)),
                $this->ranksOf($this->creators->creators($event)),
            ),
        );
    }

    /**
     * @param list<object{participantId: string, rank: int}> $rows
     *
     * @return array<string, int>
     */
    private function ranksOf(array $rows): array
    {
        $ranks = [];

        foreach ($rows as $row) {
            $ranks[$row->participantId] = $row->rank;
        }

        return $ranks;
    }

    /**
     * @param list<TitleStanding> $standings
     */
    private function winnerParticipant(array $standings): ?Participant
    {
        $winner = $standings[0] ?? null;

        if (null === $winner?->participantId) {
            return null;
        }

        return $this->participants->find(Uuid::fromString($winner->participantId));
    }

    /**
     * @param list<TitleStanding> $standings
     */
    private function winnerTeam(array $standings): ?Uuid
    {
        $winner = $standings[0] ?? null;

        if (null === $winner?->teamId) {
            return null;
        }

        return Uuid::fromString($winner->teamId);
    }
}
