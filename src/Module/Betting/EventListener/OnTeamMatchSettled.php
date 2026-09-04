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
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Teams\Contract\TeamPlayer;
use App\Module\Teams\Contract\TeamReaderInterface;
use App\Module\Teams\Event\TeamMatchSettled;
use App\Shared\Config\BetclashConfig;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * Le verdict d'un match d'équipe arrive côté jetons (doc/03-flow-partie.md §6,
 * doc/10-securite.md §2). Deux gestes, comme pour un duel :
 *
 * - le **gain de terrain** : `rewards.team_match_won` à **chaque membre** de
 *   l'équipe gagnante, capitaine compris — une écriture par joueur ;
 * - le **règlement du marché** : la cagnotte entière aux parieurs du camp de
 *   cette équipe.
 *
 * Les points, eux, ne franchissent pas cette frontière : ils restent à Teams
 * (doc/01-architecture.md §3.4). Le handler ne lit du verdict que l'équipe
 * gagnante.
 *
 * L'appartenance est lue **ici**, au moment de payer, par le contrat de
 * lecture de Teams. Il n'existe pas d'instantané de composition et le MVP n'en
 * crée pas : c'est donc l'équipe telle qu'elle est au verdict qui touche. La
 * clé d'idempotence porte le couple (match, joueur), si bien qu'un message
 * redistribué ne paie pas deux fois — et qu'un joueur déplacé après coup ne
 * déclenche pas un second versement.
 */
#[AsMessageHandler]
final readonly class OnTeamMatchSettled
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MarketRepository $markets,
        private CloseMarket $closeMarket,
        private SettleMarket $settleMarket,
        private Ledger $ledger,
        private TeamReaderInterface $teams,
        private BetclashConfig $config,
    ) {
    }

    public function __invoke(TeamMatchSettled $verdict): void
    {
        $this->reward($verdict);

        $market = $this->markets->findOneBySubject(SubjectType::TeamMatch, $verdict->teamMatchId, MarketKind::Winner);

        if (null === $market) {
            return;
        }

        $winner = $this->campOf($market, $verdict->winnerTeamId);

        if (!$winner instanceof Outcome) {
            return;
        }

        // Un match réglé sans qu'aucune manche n'ait fermé le guichet — la
        // saisie a sauté l'étape, ou l'ouverture est arrivée tard : on ferme
        // avant de payer, jamais l'inverse.
        if ($market->acceptsBets()) {
            ($this->closeMarket)($market);
        }

        // Déjà réglé, ou annulé entre-temps : on n'y retouche pas. C'est ce
        // qui rend le handler sûr au rejeu.
        if (MarketStatus::Closed !== $market->getStatus()) {
            return;
        }

        ($this->settleMarket)($market, $winner);
    }

    /** Les jetons que le terrain verse à chaque joueur de l'équipe gagnante. */
    private function reward(TeamMatchSettled $verdict): void
    {
        $amount = $this->config->betting->rewards->teamMatchWon;

        if ($amount <= 0) {
            return;
        }

        $event = $this->entityManager->find(Event::class, $verdict->eventId);

        if (!$event instanceof Event) {
            return;
        }

        foreach ($this->teams->membersOf($event, $verdict->winnerTeamId->toRfc4122()) as $member) {
            $this->pay($event, $member, $verdict, $amount);
        }
    }

    private function pay(Event $event, TeamPlayer $member, TeamMatchSettled $verdict, int $amount): void
    {
        $participant = $this->entityManager->find(Participant::class, Uuid::fromString($member->participantId));

        if (!$participant instanceof Participant) {
            return;
        }

        $this->ledger->append(new LedgerEntry(
            $event,
            $participant,
            $amount,
            LedgerKind::TeamMatchWon,
            IdempotencyKey::teamMatchWon($verdict->teamMatchId, $participant->getId()),
            \sprintf('+%d · %s gagne %d–%d', $amount, $verdict->winnerName, $verdict->winnerLegs, $verdict->loserLegs),
            ReferenceType::TeamMatch,
            $verdict->teamMatchId,
        ));
    }

    /** Le camp qui porte cette équipe, si elle est bien de ce marché. */
    private function campOf(Market $market, Uuid $teamId): ?Outcome
    {
        foreach ($market->getOutcomes() as $outcome) {
            if ($outcome->getRefTeamId()?->equals($teamId) ?? false) {
                return $outcome;
            }
        }

        return null;
    }
}
