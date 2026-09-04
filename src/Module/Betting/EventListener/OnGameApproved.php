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
use App\Module\Games\Event\GameApproved;
use App\Shared\Config\BetclashConfig;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Le jeu retenu au catalogue paie celui qui l'a apporté (MVP-23,
 * doc/03-flow-partie.md §7).
 *
 * `rewards.game_approved` — 10 jetons — au parrain, une fois par jeu. Un jeu
 * de l'organisateur n'a pas de parrain : rien n'est écrit, et ce n'est pas
 * une erreur (doc/02-base-de-donnees.md §7). C'est la même politique que la
 * prime de match d'équipe, qui se saute quand elle n'a personne à payer.
 */
#[AsMessageHandler]
final readonly class OnGameApproved
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Ledger $ledger,
        private BetclashConfig $config,
    ) {
    }

    public function __invoke(GameApproved $approval): void
    {
        $amount = $this->config->betting->rewards->gameApproved;

        if ($amount <= 0 || null === $approval->sponsorId) {
            return;
        }

        $event = $this->entityManager->find(Event::class, $approval->eventId);
        $sponsor = $this->entityManager->find(Participant::class, $approval->sponsorId);

        if (!$event instanceof Event || !$sponsor instanceof Participant) {
            return;
        }

        $this->ledger->append(new LedgerEntry(
            $event,
            $sponsor,
            $amount,
            LedgerKind::GameApproved,
            IdempotencyKey::gameApproved($approval->gameId),
            \sprintf('+%d · « %s » entre au catalogue', $amount, $approval->gameName),
            ReferenceType::Game,
            $approval->gameId,
        ));
    }
}
