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
     * @param list<OutcomeDraft> $camps
     */
    public function __invoke(
        Event $event,
        SubjectType $subjectType,
        Uuid $subjectId,
        MarketKind $kind,
        array $camps,
    ): Market {
        if (\count($camps) < 2) {
            throw new InvalidMarket(\sprintf('Un marché a besoin d\'au moins deux camps, pas %d.', \count($camps)));
        }

        // Un `DuelAnnounced` redistribué ne rouvre rien : le marché du sujet
        // existe déjà, avec son amorce et, peut-être, ses premières mises.
        $deja = $this->markets->findOneBySubject($subjectType, $subjectId, $kind);

        if (null !== $deja) {
            return $deja;
        }

        $amorce = $this->config->betting->houseSeed;

        $marche = $this->entityManager->wrapInTransaction(
            function (EntityManagerInterface $entityManager) use ($event, $subjectType, $subjectId, $kind, $camps, $amorce): Market {
                $marche = new Market($event, $subjectType, $subjectId, $kind, $this->config->betting->maxStakeRatio);
                $entityManager->persist($marche);

                foreach ($camps as $position => $brouillon) {
                    $camp = new Outcome($marche, $brouillon, $position);
                    $entityManager->persist($camp);

                    if ($amorce > 0) {
                        $this->ledger->append(new LedgerEntry(
                            $event,
                            null,
                            -$amorce,
                            LedgerKind::HouseSeed,
                            IdempotencyKey::houseSeed($camp->getId()),
                            \sprintf('Amorce de %d jetons sur %s', $amorce, $camp->getLabel()),
                            ReferenceType::Outcome,
                            $camp->getId(),
                        ));
                    }
                }

                $entityManager->flush();

                return $marche;
            },
        );

        $this->bus->dispatch(new MarketOpened($marche->getId(), $event->getId()));

        return $marche;
    }
}
