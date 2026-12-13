<?php

declare(strict_types=1);

namespace App\Module\Betting\Service;

use App\Module\Betting\Domain\CampCommitment;
use App\Module\Betting\Domain\Exception\BetRefused;
use App\Module\Betting\Domain\IdempotencyKey;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Domain\ReferenceType;
use App\Module\Betting\Domain\StakeAllowance;
use App\Module\Betting\Domain\SubjectType;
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
 * - la relecture du marché **dans** la transaction, que le diagramme de doc/06
 *   §5 prescrit entre le verrou du parieur et les gardes, et qu'on prend sous
 *   un verrou **partagé** : sans lui elle lirait « ouvert » juste avant que la
 *   fermeture s'engage, et la mise s'insérerait sur un marché fermé (#130).
 *   Partagé, donc trente parieurs ne s'attendent pas entre eux ; seule la
 *   fermeture attend, et c'est la sérialisation qu'on cherche. La prose du
 *   même §5 refuse tout verrou ici ; ADR-024 la supplante sur ce point.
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
        private MarketRoster $roster,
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
                // Les verrous d'abord : tout ce qu'on lit ensuite doit être lu
                // sous leur protection, sinon on décide sur un solde ou un
                // guichet périmés. Le parieur puis le marché, jamais l'inverse
                // — c'est l'ordre que tiennent aussi le règlement et
                // l'annulation, qui écrivent au livre avant de toucher au
                // marché, et c'est ce qui interdit l'interblocage.
                $entityManager->lock($participant, LockMode::PESSIMISTIC_WRITE);
                $entityManager->refresh($market, LockMode::PESSIMISTIC_READ);

                $this->refuseUnlessAllowed($participant, $outcome, $amount);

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
     * Le camp que ce parieur tient sur ce marché — le verrouillage du bulletin,
     * et la garde que la transaction revérifie sous verrou (MVP-10b).
     *
     * Même forme qu'`allowance()`, et pour la même raison : le repository rend
     * des lignes, le domaine en fait une règle, et l'écran comme la transaction
     * lisent cette règle-là — jamais deux calculs qui pourraient différer.
     */
    public function commitment(Market $market, Participant $participant): CampCommitment
    {
        return CampCommitment::fromCamps($this->bets->activeCampsOf($market, $participant));
    }

    /**
     * Les gardes, dans l'ordre où elles ont du sens pour celui qui les lit :
     * la partie est-elle lancée, es-tu encore là, le guichet est-il ouvert,
     * ta mise a-t-elle une forme,
     * est-ce ton duel — ou le match de ton équipe —, est-ce bien ton camp,
     * as-tu les jetons, et enfin le plafond.
     *
     * Le camp passe avant l'argent, et ce n'est pas un détail : à plafond
     * épuisé, deux refus s'appliquent, et c'est celui du camp qui dit quoi
     * faire — retirer sa mise rouvre l'autre camp **et** rend la marge.
     *
     * La partie passe avant tout le reste (MVP-19b, #96) : tant qu'elle n'est
     * pas lancée, rien de ce qui touche aux jetons n'existe, et le guichet,
     * le camp ou le plafond n'ont rien à dire de plus.
     */
    private function refuseUnlessAllowed(Participant $participant, Outcome $outcome, int $amount): void
    {
        $market = $outcome->getMarket();

        $event = $market->getEvent();

        if (!$event->isRunning()) {
            throw BetRefused::bettingUnavailable($event->getStatus());
        }

        if (ParticipantStatus::Active !== $participant->getStatus()) {
            throw BetRefused::participantInactive();
        }

        if (!$market->acceptsBets()) {
            throw BetRefused::marketClosed($market->getSubjectType());
        }

        if ($amount <= 0) {
            throw BetRefused::invalidStake($amount);
        }

        if ($this->roster->involves($market, $participant)) {
            throw SubjectType::TeamMatch === $market->getSubjectType() ? BetRefused::ownTeamMatch() : BetRefused::ownDuel();
        }

        $commitment = $this->commitment($market, $participant);

        if (!$commitment->allows($outcome->getId()->toRfc4122())) {
            throw BetRefused::campAlreadyBacked($commitment);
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
}
