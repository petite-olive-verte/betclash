<?php

declare(strict_types=1);

namespace App\Module\Betting\Service;

use App\Module\Betting\Domain\Exception\BetRefused;
use App\Module\Betting\Domain\IdempotencyKey;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Domain\ReferenceType;
use App\Module\Betting\Domain\StakeAllowance;
use App\Module\Betting\Entity\Bet;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Entity\Outcome;
use App\Module\Betting\Event\BetPlaced;
use App\Module\Betting\Repository\BetRepository;
use App\Module\Core\Domain\ParticipantStatus;
use App\Module\Core\Entity\Participant;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Poser une mise : **la** transaction sensible du projet
 * (doc/06-paris-et-cotes.md §5, doc/10-securite.md).
 *
 * Elle touche au livre de comptes, elle déplace la cote de tout le monde, et
 * c'est la seule que quelqu'un aurait intérêt à tordre. D'où la forme :
 *
 * - un verrou `FOR UPDATE` sur la ligne du parieur, pris en premier. Il
 *   sérialise **toutes** ses écritures — mise, retrait, gain — donc deux
 *   doigts sur deux téléphones ne peuvent pas dépenser le même jeton.
 * - pas de verrou sur le marché : trente parieurs s'y bousculeraient pour
 *   rien. Une mise qui arrive après la fermeture est remboursée, pas réglée.
 * - solde et mises déjà posées lus **dans** la transaction, jamais avant.
 *
 * Les refus sortent en `BetRefused` : ce sont des règles du jeu, avec un
 * message fait pour être montré au joueur tel quel.
 */
final readonly class PlaceBet
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private BetRepository $bets,
        private MarketPools $pools,
        private Wallet $wallet,
        private Ledger $ledger,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(Participant $participant, Outcome $outcome, int $amount): Bet
    {
        $market = $outcome->getMarket();

        $bet = $this->entityManager->wrapInTransaction(
            function (EntityManagerInterface $entityManager) use ($participant, $outcome, $market, $amount): Bet {
                // Le verrou d'abord : tout ce qu'on lit ensuite doit être lu
                // sous sa protection, sinon on décide sur un solde périmé.
                $entityManager->lock($participant, LockMode::PESSIMISTIC_WRITE);

                $this->refuseUnlessAllowed($participant, $market, $amount);

                $odds = $this->pools->odds($market);

                $bet = new Bet($outcome, $participant, $amount, $odds->decimal($outcome->getId()->toRfc4122()));
                $entityManager->persist($bet);

                $this->ledger->append(new LedgerEntry(
                    $market->getEvent(),
                    $participant,
                    -$amount,
                    LedgerKind::BetStake,
                    IdempotencyKey::stake($bet->getId()),
                    \sprintf('−%d · mise sur %s', $amount, $outcome->getLabel()),
                    ReferenceType::Bet,
                    $bet->getId(),
                    $participant->getId(),
                ));

                $entityManager->flush();

                return $bet;
            },
        );

        $this->bus->dispatch(new BetPlaced(
            $bet->getId(),
            $market->getId(),
            $market->getEvent()->getId(),
            $outcome->getId(),
            $participant->getId(),
            $amount,
        ));

        return $bet;
    }

    /**
     * Ce qu'il reste à ce parieur sur ce marché — le montant du bouton « max »
     * du ticket, et la borne que la transaction revérifie sous verrou.
     */
    public function allowance(Market $market, Participant $participant): StakeAllowance
    {
        return StakeAllowance::fromBalance(
            $this->wallet->balance($participant),
            $this->bets->activeStakeOf($market, $participant),
            $market->getMaxStakeRatio(),
        );
    }

    /**
     * Les gardes, dans l'ordre où elles ont du sens pour celui qui les lit :
     * es-tu encore là, le guichet est-il ouvert, ta mise a-t-elle une forme,
     * est-ce ton duel, as-tu les jetons, et enfin le plafond.
     */
    private function refuseUnlessAllowed(Participant $participant, Market $market, int $amount): void
    {
        if (ParticipantStatus::Active !== $participant->getStatus()) {
            throw BetRefused::participantInactive();
        }

        if (!$market->acceptsBets()) {
            throw BetRefused::marketClosed();
        }

        if ($amount <= 0) {
            throw BetRefused::invalidStake($amount);
        }

        if ($this->isASide($market, $participant)) {
            throw BetRefused::ownDuel();
        }

        $allowance = $this->allowance($market, $participant);
        $balance = $this->wallet->balance($participant);

        if ($amount > $balance) {
            throw BetRefused::insufficientTokens($balance);
        }

        if (!$allowance->allows($amount)) {
            throw BetRefused::stakeCapExceeded($allowance->remaining());
        }
    }

    /**
     * Le parieur est-il un des camps ? La question se règle sans sortir de
     * Betting : le camp d'un duel porte l'identifiant de son joueur, et c'est
     * tout ce dont on a besoin (doc/01-architecture.md §3.4).
     *
     * L'interdiction sur le match de son équipe demande, elle, de connaître
     * les équipes : elle arrivera avec elles (MVP-21).
     */
    private function isASide(Market $market, Participant $participant): bool
    {
        foreach ($market->getOutcomes() as $outcome) {
            if ($outcome->getRefParticipantId()?->equals($participant->getId()) ?? false) {
                return true;
            }
        }

        return false;
    }
}
