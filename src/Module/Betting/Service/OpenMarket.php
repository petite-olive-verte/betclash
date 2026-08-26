<?php

declare(strict_types=1);

namespace App\Module\Betting\Service;

use App\Module\Betting\Domain\Exception\InvalidMarket;
use App\Module\Betting\Domain\IdempotencyKey;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\OutcomeDraft;
use App\Module\Betting\Domain\ReferenceType;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Entity\Outcome;
use App\Module\Betting\Event\MarketOpened;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Core\Entity\Event;
use App\Shared\Config\BetclashConfig;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Ouvrir un marché : ses camps, et l'amorce de la maison sur chacun
 * (doc/06-paris-et-cotes.md §8).
 *
 * L'amorce — 5 jetons par camp — n'est pas une décoration : sans elle, le
 * premier parieur d'un duel ferait face à une cagnotte adverse vide, donc à
 * une cote qui n'existe pas. La maison apporte, elle ne prend jamais : ces
 * jetons partent avec la cagnotte au camp gagnant.
 *
 * Le plafond de mise est **copié** de la configuration ici, une fois pour
 * toutes : le marché garde sa règle même si l'édition change d'avis.
 */
final readonly class OpenMarket
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MarketRepository $markets,
        private Ledger $ledger,
        private BetclashConfig $config,
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * @param list<OutcomeDraft> $outcomes
     */
    public function __invoke(
        Event $event,
        SubjectType $subjectType,
        Uuid $subjectId,
        MarketKind $kind,
        array $outcomes,
    ): Market {
        if (\count($outcomes) < 2) {
            throw new InvalidMarket(\sprintf('Un marché a besoin d\'au moins deux camps, pas %d.', \count($outcomes)));
        }

        // Un `DuelAnnounced` redistribué ne rouvre rien : le marché du sujet
        // existe déjà, avec son amorce et, peut-être, ses premières mises.
        $already = $this->markets->findOneBySubject($subjectType, $subjectId, $kind);

        if (null !== $already) {
            return $already;
        }

        $seed = $this->config->betting->houseSeed;

        $market = $this->entityManager->wrapInTransaction(
            function (EntityManagerInterface $entityManager) use ($event, $subjectType, $subjectId, $kind, $outcomes, $seed): Market {
                $market = new Market($event, $subjectType, $subjectId, $kind, $this->config->betting->maxStakeRatio);
                $entityManager->persist($market);

                foreach ($outcomes as $position => $draft) {
                    $outcome = new Outcome($market, $draft, $position);
                    $entityManager->persist($outcome);

                    if ($seed > 0) {
                        $this->ledger->append(new LedgerEntry(
                            $event,
                            null,
                            -$seed,
                            LedgerKind::HouseSeed,
                            IdempotencyKey::houseSeed($outcome->getId()),
                            \sprintf('Amorce de %d jetons sur %s', $seed, $outcome->getLabel()),
                            ReferenceType::Outcome,
                            $outcome->getId(),
                        ));
                    }
                }

                $entityManager->flush();

                return $market;
            },
        );

        $this->bus->dispatch(new MarketOpened($market->getId(), $event->getId()));

        return $market;
    }
}
