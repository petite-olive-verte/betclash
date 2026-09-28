<?php

declare(strict_types=1);

namespace App\Module\Duels\Service;

use App\Module\Core\Entity\Event;
use App\Module\Duels\Contract\GridDuel;
use App\Module\Duels\Contract\GridRound;
use App\Module\Duels\Contract\RoundGridReaderInterface;
use App\Module\Duels\Domain\DuelStatus;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Repository\RoundRepository;
use App\Module\Games\Contract\CatalogueReaderInterface;

/**
 * La grille des tours, aplatie pour sortir de Duels (MVP-17).
 *
 * Les tours partent du plus récent : c'est celui sur lequel on parie. Au sein
 * d'un tour, l'ordre suit l'état — en cours, à venir, puis ce qui est joué —
 * et l'ordre de passage départage : c'est la file du tour, celle dans laquelle
 * les duels s'enchaînent (#99). Un joker attend son passage avec les duels
 * annoncés : il se joue lui aussi (#123).
 *
 * Les duels **annulés** sont affichés : doc/14-design-brief.md §7 en fait une
 * variante de la carte de duel, et les requêtes qui les écartent portent sur
 * le calcul — apparier, classer — où un duel qui n'a pas eu lieu ne doit rien
 * peser. L'affichage est une autre question.
 */
final readonly class RoundGridReader implements RoundGridReaderInterface
{
    /**
     * L'ordre d'affichage des états au sein d'un tour : ce qui se joue
     * maintenant d'abord, ce qui n'a pas eu lieu en dernier.
     */
    private const array ORDER = [
        DuelStatus::Running->value => 0,
        // Le joker partage le rang de l'annoncé : il se joue, donc il attend son
        // passage comme les autres, et c'est la position qui les départage. Il
        // reste ainsi « dans la grille, à son passage » (#123) — l'exempt
        // d'avant, qui ne passait pas, fermait la liste.
        DuelStatus::Announced->value => 1,
        DuelStatus::Joker->value => 1,
        DuelStatus::Settled->value => 2,
        DuelStatus::Cancelled->value => 3,
    ];

    public function __construct(
        private RoundRepository $rounds,
        private CatalogueReaderInterface $catalogue,
    ) {
    }

    public function grid(Event $event): array
    {
        $games = $this->gameNames($event);
        $grid = [];

        foreach (\array_reverse($this->rounds->of($event)) as $round) {
            $grid[] = new GridRound(
                $round->getNumber(),
                $round->getStatus(),
                $games[$round->getGameId()->toRfc4122()] ?? null,
                $this->duelsOf($round),
            );
        }

        return $grid;
    }

    /**
     * @return list<GridDuel>
     */
    private function duelsOf(Round $round): array
    {
        $duels = $round->getDuels();

        \usort($duels, static fn (Duel $a, Duel $b): int => [self::ORDER[$a->getStatus()->value], $a->getPosition() ?? \PHP_INT_MAX]
            <=> [self::ORDER[$b->getStatus()->value], $b->getPosition() ?? \PHP_INT_MAX]);

        return \array_map(
            static fn (Duel $duel): GridDuel => new GridDuel(
                $duel->getId()->toRfc4122(),
                $duel->getStatus(),
                $duel->getParticipantA()->getId()->toRfc4122(),
                $duel->getParticipantA()->getNickname(),
                $duel->getParticipantA()->getAvatar(),
                $duel->getParticipantB()?->getId()->toRfc4122(),
                $duel->getParticipantB()?->getNickname(),
                $duel->getParticipantB()?->getAvatar(),
                $duel->getPosition(),
                $duel->getScoreA(),
                $duel->getScoreB(),
            ),
            $duels,
        );
    }

    /**
     * Le catalogue, une fois pour toute la grille : un nom de jeu par
     * identifiant. Un jeu retiré du catalogue après coup n'en a plus, et
     * l'écran s'en passe plutôt que d'inventer un libellé.
     *
     * @return array<string, string>
     */
    private function gameNames(Event $event): array
    {
        $names = [];

        foreach ($this->catalogue->forDuels($event) as $game) {
            $names[$game->id->toRfc4122()] = $game->name;
        }

        return $names;
    }
}
