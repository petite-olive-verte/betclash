<?php

declare(strict_types=1);

namespace App\Module\Betting\EventListener;

use App\Module\Betting\Domain\IdempotencyKey;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Domain\ReferenceType;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Service\Ledger;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Teams\Contract\TeamReaderInterface;
use App\Module\Teams\Event\TeamBattleSettled;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * Une bataille gagnée (#278) paie comme un match gagné : `rewards.team_match_won`
 * à chaque membre de l'équipe du survivant. Pas de marché à régler : une
 * bataille n'en ouvre pas. La clé d'idempotence porte le couple (bataille,
 * joueur), comme celle d'un match.
 */
#[AsMessageHandler]
final readonly class OnTeamBattleSettled
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TeamReaderInterface $teams,
        private Ledger $ledger,
    ) {
    }

    public function __invoke(TeamBattleSettled $verdict): void
    {
        $event = $this->entityManager->find(Event::class, $verdict->eventId);

        if (!$event instanceof Event) {
            return;
        }

        $amount = $event->getRules()->betting->rewards->teamMatchWon;

        if ($amount <= 0) {
            return;
        }

        foreach ($this->teams->membersOf($event, $verdict->winnerTeamId->toRfc4122()) as $member) {
            $participant = $this->entityManager->find(Participant::class, Uuid::fromString($member->participantId));

            if (!$participant instanceof Participant) {
                continue;
            }

            $this->ledger->append(new LedgerEntry(
                $event,
                $participant,
                $amount,
                LedgerKind::TeamMatchWon,
                IdempotencyKey::teamBattleWon($verdict->teamBattleId, $participant->getId()),
                \sprintf('+%d · %s gagne la bataille, %s dernier debout', $amount, $verdict->winnerName, $verdict->survivorNickname),
                ReferenceType::TeamBattle,
                $verdict->teamBattleId,
            ));
        }
    }
}
