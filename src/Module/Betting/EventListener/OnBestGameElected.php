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
use App\Module\Games\Event\BestGameElected;
use App\Shared\Config\BetclashConfig;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Le meilleur jeu du week-end **pourrait** payer son parrain (MVP-23,
 * doc/03-flow-partie.md §7).
 *
 * `rewards.best_game` vaut 0 depuis le 30 septembre 2026 : l'organisateur a
 * décidé que le vote ne rapporte plus de jetons, seulement des points au
 * classement des créateurs. Le réglage reste, à zéro, pour qu'on puisse
 * remettre une prime sans réécrire le listener ; à zéro, il ne verse rien.
 * Quand il paie : pour avoir apporté le jeu que la salle a
 * préféré. Personne n'est payé quand le jeu élu est celui de l'organisateur :
 * une écriture non-maison sans participant est refusée par construction, et
 * un jeu sans proposeur n'a pas de parrain (doc/02-base-de-donnees.md §7).
 *
 * La clé d'idempotence porte la **phase**, pas le jeu : chaque scrutin est une
 * élection, et un parrain élu aux deux touche deux fois. Un message
 * redistribué, lui, ne paie pas une seconde.
 */
#[AsMessageHandler]
final readonly class OnBestGameElected
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Ledger $ledger,
        private BetclashConfig $config,
    ) {
    }

    public function __invoke(BestGameElected $election): void
    {
        $amount = $this->config->betting->rewards->bestGame;

        if ($amount <= 0 || null === $election->sponsorId) {
            return;
        }

        $event = $this->entityManager->find(Event::class, $election->eventId);
        $sponsor = $this->entityManager->find(Participant::class, $election->sponsorId);

        if (!$event instanceof Event || !$sponsor instanceof Participant) {
            return;
        }

        $this->ledger->append(new LedgerEntry(
            $event,
            $sponsor,
            $amount,
            LedgerKind::BestGame,
            IdempotencyKey::bestGame($election->phaseId),
            \sprintf('+%d · « %s » élu meilleur jeu', $amount, $election->gameName),
            ReferenceType::Game,
            $election->gameId,
        ));
    }
}
