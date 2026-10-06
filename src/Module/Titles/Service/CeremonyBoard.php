<?php

declare(strict_types=1);

namespace App\Module\Titles\Service;

use App\Module\Core\Entity\Event;
use App\Module\Titles\Contract\CeremonyReaderInterface;
use App\Module\Titles\Contract\DecoratedTitle;
use App\Module\Titles\Domain\TitleKey;
use App\Module\Titles\Entity\Title;
use App\Module\Titles\Repository\TitleRepository;

/**
 * La cérémonie, telle que le mur et le desk la lisent (MVP-24).
 */
final readonly class CeremonyBoard implements CeremonyReaderInterface
{
    public function __construct(private TitleRepository $titles)
    {
    }

    public function titles(Event $event): array
    {
        return \array_map(
            static fn (Title $title): DecoratedTitle => new DecoratedTitle(
                $title->getId()->toRfc4122(),
                $title->getKey()->value,
                $title->getLabel(),
                $title->getPosition(),
                $title->isRevealed(),
                $title->getStandings(),
            ),
            $this->titles->ofEvent($event),
        );
    }

    public function next(Event $event): ?DecoratedTitle
    {
        foreach ($this->titles($event) as $title) {
            if (!$title->revealed) {
                return $title;
            }
        }

        return null;
    }

    public function current(Event $event): ?DecoratedTitle
    {
        $revealed = $this->revealed($event);

        return $revealed[\count($revealed) - 1] ?? null;
    }

    public function alreadyAwarded(Event $event): array
    {
        return \array_slice($this->revealed($event), 0, -1);
    }

    public function left(Event $event): int
    {
        return \count(\array_filter($this->titles($event), static fn (DecoratedTitle $title): bool => !$title->revealed));
    }

    public function withholdsTheBestCreator(Event $event): bool
    {
        $titles = $this->titles($event);

        foreach ($titles as $title) {
            if (TitleKey::BestCreator->value === $title->key) {
                return !$title->revealed;
            }
        }

        return [] === $titles;
    }

    /**
     * Les titres découverts, dans l'ordre où la salle les a vus.
     *
     * @return list<DecoratedTitle>
     */
    private function revealed(Event $event): array
    {
        return \array_values(\array_filter($this->titles($event), static fn (DecoratedTitle $title): bool => $title->revealed));
    }
}
