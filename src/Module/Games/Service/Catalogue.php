<?php

declare(strict_types=1);

namespace App\Module\Games\Service;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Games\Contract\CatalogueEntry;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Module\Games\Domain\GameFormat;
use App\Module\Games\Entity\Game;
use App\Module\Games\Repository\GameRepository;
use Symfony\Component\Uid\Uuid;

/**
 * La lecture du catalogue, réduite à ce dont l'appariement a besoin.
 */
final readonly class Catalogue implements CatalogueReaderInterface
{
    public function __construct(private GameRepository $games)
    {
    }

    public function forDuels(Event $event): array
    {
        return $this->entries($event, GameFormat::Duel);
    }

    public function forTeams(Event $event): array
    {
        return $this->entries($event, GameFormat::Team);
    }

    public function broughtBy(Participant $participant): ?CatalogueEntry
    {
        $game = $this->games->broughtBy($participant->getEvent(), $participant);

        return $game instanceof Game ? self::entry($game) : null;
    }

    public function find(Event $event, Uuid $gameId): ?CatalogueEntry
    {
        $game = $this->games->find($gameId);

        return $game instanceof Game && $game->getEvent()->getId()->equals($event->getId()) ? self::entry($game) : null;
    }

    private static function entry(Game $game): CatalogueEntry
    {
        return new CatalogueEntry($game->getId(), $game->getName(), $game->getRules(), $game->getWinCondition(), $game->getScoring(), $game->opensBets());
    }

    /**
     * @return list<CatalogueEntry>
     */
    private function entries(Event $event, GameFormat $format): array
    {
        return \array_map(
            self::entry(...),
            $this->games->approved($event, $format),
        );
    }
}
