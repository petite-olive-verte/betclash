<?php

declare(strict_types=1);

namespace App\Module\Duels\Service;

use App\Module\Admin\Contract\PenaltyReaderInterface;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Duels\Domain\DuelOutcome;
use App\Module\Duels\Domain\IndividualRanking;
use App\Module\Duels\Entity\RankingSnapshot;
use App\Module\Duels\Event\IndividualRankingUpdated;
use App\Module\Duels\Repository\DuelRepository;
use App\Module\Duels\Repository\RankingSnapshotRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Rejouer le classement de l'édition entière, des duels réglés au cache de
 * lecture (MVP-15, doc/02-base-de-donnees.md §4).
 *
 * Entier, et non par différence : un verdict change les points de deux
 * joueurs, mais le **Buchholz** de tous ceux qui les ont croisés, et les rangs
 * de ceux qui n'ont rien joué. Vingt duels et vingt joueurs se recomptent en
 * quelques millisecondes ; un delta, lui, se tromperait en silence.
 *
 * Le service est donc idempotent par construction : deux passages sur les
 * mêmes duels écrivent la même chose. Lecture et écriture tiennent dans la
 * même transaction, pour que deux verdicts simultanés ne s'écrasent pas l'un
 * l'autre avec un classement à demi lu.
 */
final readonly class RecomputeRanking
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ParticipantRepository $participants,
        private DuelRepository $duels,
        private RankingSnapshotRepository $snapshots,
        private PenaltyReaderInterface $penalties,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(Event $event): void
    {
        $this->entityManager->wrapInTransaction(function () use ($event): void {
            $outcomes = $this->duels->outcomes($event);
            $classified = $this->classified($event, $outcomes);
            $ranking = IndividualRanking::of(
                \array_keys($classified),
                $outcomes,
                $this->penalties->pointsByParticipant($event),
            );

            $known = [];

            foreach ($this->snapshots->individual($event) as $snapshot) {
                $known[$snapshot->getParticipant()->getId()->toRfc4122()] = $snapshot;
            }

            foreach ($ranking as $row) {
                $snapshot = $known[$row->participantId] ?? $this->open($event, $classified[$row->participantId]);
                $snapshot->record($row);
            }

            $this->entityManager->flush();
        });

        $this->bus->dispatch(new IndividualRankingUpdated($event->getId()));
    }

    /**
     * Qui figure au classement : les joueurs de l'appariement, plus tous ceux
     * qui ont déjà joué un duel réglé, plus les porteurs d'une ligne de cache.
     *
     * Les deux derniers groupes comptent pour le forfait. Un participant
     * `withdrawn` quitte l'appariement mais « garde ses points, ses jetons et
     * son historique » (`Participant::withdraw()`, doc/10-securite.md §5) : le
     * laisser tomber du classement effacerait des duels qui ont bien eu lieu.
     *
     * Le troisième groupe est le moins évident, et c'est celui qui manquait.
     * Un forfaitaire parti **sans un seul duel réglé** n'est ni dans
     * l'appariement, ni dans les verdicts : sans lui, sa ligne de la veille
     * n'est jamais réécrite. Elle reste figée pendant que les rangs des autres
     * se recalculent — et vient s'asseoir sur le rang d'un joueur qui a
     * continué à marquer, à égalité de façade avec lui. On reprend donc tous
     * ceux qui ont déjà une ligne : rejouer le classement, c'est rejouer
     * chacune d'elles (MVP-19).
     *
     * @param list<DuelOutcome> $outcomes
     *
     * @return array<string, Participant> indexé par identifiant
     */
    private function classified(Event $event, array $outcomes): array
    {
        $classified = [];

        foreach ($this->participants->players($event) as $player) {
            $classified[$player->getId()->toRfc4122()] = $player;
        }

        foreach ($this->snapshots->individual($event) as $snapshot) {
            $ranked = $snapshot->getParticipant();
            $classified[$ranked->getId()->toRfc4122()] = $ranked;
        }

        foreach ($outcomes as $outcome) {
            foreach ([$outcome->winnerId, $outcome->loserId] as $id) {
                if (isset($classified[$id])) {
                    continue;
                }

                $participant = $this->entityManager->find(Participant::class, Uuid::fromString($id));

                if ($participant instanceof Participant) {
                    $classified[$id] = $participant;
                }
            }
        }

        return $classified;
    }

    private function open(Event $event, Participant $player): RankingSnapshot
    {
        $snapshot = new RankingSnapshot($event, $player);
        $this->entityManager->persist($snapshot);

        return $snapshot;
    }
}
