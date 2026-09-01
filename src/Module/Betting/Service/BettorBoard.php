<?php

declare(strict_types=1);

namespace App\Module\Betting\Service;

use App\Module\Betting\Contract\BettorRankingReaderInterface;
use App\Module\Betting\Contract\RankedBettor;
use App\Module\Betting\Domain\BettorRanking;
use App\Module\Betting\Domain\BettorRow;
use App\Module\Betting\Repository\LedgerEntryRepository;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use Symfony\Component\Uid\Uuid;

/**
 * Le classement des parieurs, du livre de comptes à l'écran (MVP-17).
 *
 * Le peuplement est celui de la requête de référence
 * (doc/02-base-de-donnees.md §10) : un `GROUP BY` sur le livre, sans jointure
 * sur les participants. Y figure donc **qui a parié**, joueur comme
 * spectateur — les deux reçoivent leurs jetons à l'entrée, seul l'appariement
 * les sépare.
 *
 * Les pseudos sont relus d'un coup, sans filtre d'état : un forfait garde ses
 * paris, et ses jetons ont pesé sur les cotes de la salle.
 *
 * Le rangement, lui, est pur et testé sans base (`Domain\BettorRanking`).
 */
final readonly class BettorBoard implements BettorRankingReaderInterface
{
    public function __construct(
        private LedgerEntryRepository $ledger,
        private ParticipantRepository $participants,
    ) {
    }

    public function bettors(Event $event): array
    {
        $rows = BettorRanking::of($this->ledger->bettingNets($event));
        $bettors = $this->bettorsById($rows);
        $ranked = [];

        foreach ($rows as $row) {
            $participant = $bettors[$row->participantId] ?? null;

            if (!$participant instanceof Participant) {
                continue;
            }

            $ranked[] = new RankedBettor(
                $row->participantId,
                $participant->getNickname(),
                $participant->getAvatar(),
                $row->rank,
                $row->net,
            );
        }

        return $ranked;
    }

    /**
     * @param list<BettorRow> $rows
     *
     * @return array<string, Participant>
     */
    private function bettorsById(array $rows): array
    {
        $ids = \array_map(static fn (BettorRow $row): Uuid => Uuid::fromString($row->participantId), $rows);
        $bettors = [];

        foreach ($this->participants->findBy(['id' => $ids]) as $participant) {
            $bettors[$participant->getId()->toRfc4122()] = $participant;
        }

        return $bettors;
    }
}
