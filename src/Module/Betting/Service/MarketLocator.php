<?php

declare(strict_types=1);

namespace App\Module\Betting\Service;

use App\Module\Betting\Contract\MarketLocatorInterface;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\MarketStatus;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Core\Entity\Event;
use Symfony\Component\Uid\Uuid;

/**
 * Ce que Betting laisse lire de ses marchés au reste de l'application
 * (MVP-17 pour l'adresse, MVP-18 pour l'instantané).
 *
 * Un duel sans marché — un exempt, un duel annulé avant l'ouverture — n'a pas
 * d'entrée dans les tableaux rendus : c'est ce qui évite le lien mort dans la
 * grille du joueur (récit 4) et la fausse cote sur le mur (récit 16).
 */
final readonly class MarketLocator implements MarketLocatorInterface
{
    public function __construct(
        private MarketRepository $markets,
        private MarketSnapshots $snapshots,
    ) {
    }

    public function marketsOfDuels(Event $event, array $duelIds): array
    {
        return \array_map(
            static fn (Market $market): string => $market->getId()->toRfc4122(),
            $this->ofDuels($event, $duelIds),
        );
    }

    public function snapshotsOfDuels(Event $event, array $duelIds): array
    {
        return $this->snapshots->ofAll($this->ofDuels($event, $duelIds));
    }

    public function countRefundableMarketsOfDuels(Event $event, array $duelIds): int
    {
        return self::refundable($this->ofDuels($event, $duelIds));
    }

    public function countRefundableMarketsOfTeamMatches(Event $event, array $teamMatchIds): int
    {
        return self::refundable($this->ofSubjects($event, SubjectType::TeamMatch, $teamMatchIds));
    }

    public function marketsOfTeamMatches(Event $event, array $teamMatchIds): array
    {
        return \array_map(
            static fn (Market $market): string => $market->getId()->toRfc4122(),
            $this->ofSubjects($event, SubjectType::TeamMatch, $teamMatchIds),
        );
    }

    public function snapshotsOfTeamMatches(Event $event, array $teamMatchIds): array
    {
        return $this->snapshots->ofAll($this->ofSubjects($event, SubjectType::TeamMatch, $teamMatchIds));
    }

    /**
     * Ni seulement les marchés `open` : un marché `closed` — les paris fermés
     * au coup d'envoi, le sujet pas encore réglé — rend lui aussi ses mises.
     *
     * @param array<string, Market> $markets
     */
    private static function refundable(array $markets): int
    {
        return \count(\array_filter(
            $markets,
            static fn (Market $market): bool => !\in_array(
                $market->getStatus(),
                [MarketStatus::Settled, MarketStatus::Voided],
                true,
            ),
        ));
    }

    /**
     * @param list<string> $duelIds
     *
     * @return array<string, Market> identifiant du duel => son marché
     */
    private function ofDuels(Event $event, array $duelIds): array
    {
        return $this->ofSubjects($event, SubjectType::Duel, $duelIds);
    }

    /**
     * @param list<string> $subjectIds
     *
     * @return array<string, Market> identifiant du sujet => son marché
     */
    private function ofSubjects(Event $event, SubjectType $type, array $subjectIds): array
    {
        $subjects = \array_map(static fn (string $id): Uuid => Uuid::fromString($id), $subjectIds);

        return $this->markets->ofSubjects($event, $type, $subjects, MarketKind::Winner);
    }
}
