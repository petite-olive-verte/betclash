<?php

declare(strict_types=1);

namespace App\Module\Betting\EventListener;

use App\Module\Betting\Domain\IdempotencyKey;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\ReferenceType;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Betting\Service\Ledger;
use App\Module\Betting\Service\VoidMarket;
use App\Module\Core\Entity\Participant;
use App\Module\Duels\Event\DuelCancelled;
use App\Shared\Config\BetclashConfig;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Un duel annulé rend ses mises, entières (doc/06-paris-et-cotes.md §7).
 *
 * Betting ne va rien lire chez Duels : le duel n'est ici qu'un identifiant de
 * sujet, et le motif du commissaire voyage avec l'annonce — c'est lui qu'on
 * lit ensuite sur la ligne du livre, à côté du remboursement.
 *
 * Un duel sans marché — un joker, une partie où l'on ne parie pas — ne fait
 * rien de ce côté-là. Un marché **déjà réglé**, si : depuis MVP-26, la
 * commande console annule un duel après son verdict, et `VoidMarket` reprend
 * alors les gains avant de rendre les mises.
 *
 * Le gain de terrain du vainqueur repart par la même occasion. Betting ne va
 * pas le chercher chez Duels : l'ancien vainqueur voyage avec l'annonce, comme
 * le motif.
 */
#[AsMessageHandler]
final readonly class OnDuelCancelled
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MarketRepository $markets,
        private VoidMarket $voidMarket,
        private Ledger $ledger,
        private BetclashConfig $config,
    ) {
    }

    public function __invoke(DuelCancelled $cancelled): void
    {
        $this->clawBackReward($cancelled);

        $market = $this->markets->findOneBySubject(SubjectType::Duel, $cancelled->duelId, MarketKind::Winner);

        if (null === $market) {
            return;
        }

        ($this->voidMarket)($market, $cancelled->reason);
    }

    /**
     * La prime du vainqueur repart : le duel n'a pas eu lieu, il n'y a pas de
     * terrain gagné. La clé nomme le duel, donc une commande relancée ne
     * reprend pas deux fois.
     */
    private function clawBackReward(DuelCancelled $cancelled): void
    {
        $amount = $this->config->betting->rewards->duelWon;

        if (null === $cancelled->previousWinnerId || $amount <= 0) {
            return;
        }

        $winner = $this->entityManager->find(Participant::class, $cancelled->previousWinnerId);

        if (!$winner instanceof Participant) {
            return;
        }

        $this->ledger->append(new LedgerEntry(
            $winner->getEvent(),
            $winner,
            -$amount,
            LedgerKind::RewardClawback,
            IdempotencyKey::rewardClawback($cancelled->duelId),
            \mb_substr(\sprintf('−%d · duel annulé : %s', $amount, $cancelled->reason), 0, 120),
            ReferenceType::Duel,
            $cancelled->duelId,
        ));
    }
}
