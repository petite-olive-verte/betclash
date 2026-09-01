<?php

declare(strict_types=1);

namespace App\Module\Betting\Service;

use App\Module\Betting\Contract\MarketLocatorInterface;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Core\Entity\Event;
use Symfony\Component\Uid\Uuid;

/**
 * L'adresse du marché d'un duel (MVP-17).
 *
 * Un duel sans marché — un exempt, un duel annulé avant l'ouverture — n'a pas
 * d'entrée dans le tableau rendu : c'est ce qui évite le lien mort dans la
 * grille (récit 4).
 */
final readonly class MarketLocator implements MarketLocatorInterface
{
    public function __construct(private MarketRepository $markets)
    {
    }

    public function marketsOfDuels(Event $event, array $duelIds): array
    {
        $subjects = \array_map(static fn (string $duelId): Uuid => Uuid::fromString($duelId), $duelIds);

        return \array_map(
            static fn (Market $market): string => $market->getId()->toRfc4122(),
            $this->markets->ofSubjects($event, SubjectType::Duel, $subjects, MarketKind::Winner),
        );
    }
}
