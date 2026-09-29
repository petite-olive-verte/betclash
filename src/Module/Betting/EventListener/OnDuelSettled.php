<?php

declare(strict_types=1);

namespace App\Module\Betting\EventListener;

use App\Module\Betting\Domain\IdempotencyKey;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\MarketStatus;
use App\Module\Betting\Domain\ReferenceType;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Entity\Outcome;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Betting\Service\CloseMarket;
use App\Module\Betting\Service\Ledger;
use App\Module\Betting\Service\SettleMarket;
use App\Module\Core\Entity\Participant;
use App\Module\Duels\Event\DuelSettled;
use App\Shared\Config\BetclashConfig;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * Le verdict d'un duel arrive côté jetons, et il y fait deux choses
 * (doc/03-flow-partie.md §4, doc/10-securite.md §2) :
 *
 * - le **gain de terrain** : +10 jetons au vainqueur, une des quatre lignes
 *   par lesquelles le jeu verse à la cagnotte ;
 * - le **règlement du marché** : la cagnotte entière aux parieurs du camp
 *   gagnant.
 *
 * Les points, eux, ne franchissent pas cette frontière : ils restent à Duels
 * (doc/01-architecture.md §3.4). Le handler ne lit du verdict que le
 * vainqueur, et le camp qui tenait le joker.
 *
 * Un **duel joker** se règle comme un autre — la salle a parié, elle est
 * payée — mais son porteur n'a « ni point, ni jeton » (#135) : le gain de
 * terrain n'est pas versé quand c'est lui qui gagne. Aucune ligne n'est donc
 * écrite, et il n'y en aura aucune à reprendre si le duel est annulé après
 * coup (ADR-003).
 *
 * Il est idempotent des deux côtés : la clé du ledger tient le crédit, la
 * machine à états du marché tient le règlement. Un message redistribué ne
 * paie donc pas deux fois.
 */
#[AsMessageHandler]
final readonly class OnDuelSettled
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MarketRepository $markets,
        private CloseMarket $closeMarket,
        private SettleMarket $settleMarket,
        private Ledger $ledger,
        private BetclashConfig $config,
    ) {
    }

    public function __invoke(DuelSettled $verdict): void
    {
        $this->reward($verdict);

        $market = $this->markets->findOneBySubject(SubjectType::Duel, $verdict->duelId, MarketKind::Winner);

        if (null === $market) {
            return;
        }

        $winner = $this->campOf($market, $verdict->winnerId);

        if (!$winner instanceof Outcome) {
            return;
        }

        // Un duel réglé sans qu'aucune manche n'ait fermé le guichet — la
        // saisie a sauté l'étape, ou le message d'ouverture est arrivé tard :
        // on ferme avant de payer, jamais l'inverse.
        if ($market->acceptsBets()) {
            ($this->closeMarket)($market);
        }

        // Déjà réglé, ou annulé entre-temps : on n'y retouche pas. C'est ce
        // qui rend le handler sûr au rejeu — la machine à états dit non, et
        // c'est bien qu'elle dise non plutôt que de payer deux fois.
        if (MarketStatus::Closed !== $market->getStatus()) {
            return;
        }

        ($this->settleMarket)($market, $winner);
    }

    /** Les jetons que le terrain verse au vainqueur. */
    private function reward(DuelSettled $verdict): void
    {
        // Le vainqueur tenait le joker : il n'a rien à gagner de ce duel-là
        // (#135). Le marché, lui, se règle quand même — c'est l'appelant qui
        // s'en charge, juste après.
        if ($verdict->jokerId?->equals($verdict->winnerId) ?? false) {
            return;
        }

        $amount = $this->config->betting->rewards->duelWon;

        if ($amount <= 0) {
            return;
        }

        $winner = $this->entityManager->find(Participant::class, $verdict->winnerId);

        if (!$winner instanceof Participant) {
            return;
        }

        $this->ledger->append(new LedgerEntry(
            $winner->getEvent(),
            $winner,
            $amount,
            LedgerKind::DuelWon,
            IdempotencyKey::duelWon($verdict->duelId),
            \sprintf('+%d · duel gagné %d–%d', $amount, $verdict->winnerLegs, $verdict->loserLegs),
            ReferenceType::Duel,
            $verdict->duelId,
        ));
    }

    /** Le camp qui porte ce joueur, s'il est encore de ce marché. */
    private function campOf(Market $market, Uuid $participantId): ?Outcome
    {
        foreach ($market->getOutcomes() as $outcome) {
            if ($outcome->getRefParticipantId()?->equals($participantId) ?? false) {
                return $outcome;
            }
        }

        return null;
    }
}
