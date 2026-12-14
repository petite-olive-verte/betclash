<?php

declare(strict_types=1);

namespace App\Module\Games\Service;

use App\Module\Core\Entity\Event;
use App\Module\Games\Contract\CatalogueEditorInterface;
use App\Module\Games\Contract\CatalogueGame;
use App\Module\Games\Contract\GameDraft;
use App\Module\Games\Contract\ScoringMode;
use App\Module\Games\Domain\ChristmasCatalogue;
use App\Module\Games\Domain\Exception\GameRefused;
use App\Module\Games\Domain\GameFormat;
use App\Module\Games\Domain\StarterCatalogue;
use App\Module\Games\Entity\Game;
use App\Module\Games\Repository\GameRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Le catalogue vu de l'assistant de l'organisateur (#173). Il passe par les
 * mêmes services que le desk (`AddGame`, `RetireGame`, `ApproveGame`) : un jeu
 * entre et sort sous les mêmes règles, d'où qu'on le touche.
 */
final readonly class CatalogueEditor implements CatalogueEditorInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private GameRepository $games,
        private AddGame $add,
        private RetireGame $retire,
        private ApproveGame $approve,
    ) {
    }

    public function games(Event $event): array
    {
        return \array_map(
            static fn (Game $game): CatalogueGame => new CatalogueGame(
                $game->getId(),
                $game->getName(),
                $game->getFormat()->label(),
                $game->getFormat()->icon(),
                $game->getLegDurationMin(),
                $game->getMaterial(),
                $game->getScoring(),
                $game->opensBets(),
                GameFormat::Team === $game->getFormat(),
            ),
            $this->games->catalogue($event),
        );
    }

    public function formats(): array
    {
        $formats = [];

        foreach (GameFormat::cases() as $format) {
            $formats[$format->value] = $format->label();
        }

        return $formats;
    }

    public function add(Event $event, GameDraft $draft): ?string
    {
        try {
            ($this->add)($event, [
                'name' => $draft->name,
                'material' => $draft->material,
                'rules' => $draft->rules,
                'win' => $draft->win,
                'format' => $draft->format,
                'duration' => $draft->duration,
                'scoring' => $draft->scoring,
                'betting' => $draft->betting,
                // Pas de parrain : c'est l'organisateur qui ajoute.
                'sponsor' => '',
            ]);
        } catch (GameRefused $refusal) {
            return $refusal->getMessage();
        }

        return null;
    }

    public function scorings(): array
    {
        $scorings = [];

        foreach (ScoringMode::cases() as $scoring) {
            $scorings[$scoring->value] = $scoring->label();
        }

        return $scorings;
    }

    public function configure(Event $event, Uuid $gameId, string $scoring, string $betting): ?string
    {
        $game = $this->games->find($gameId);

        if (!$game instanceof Game || !$game->getEvent()->getId()->equals($event->getId())) {
            return null;
        }

        $mode = ScoringMode::fromChoice($scoring);

        if (!$mode instanceof ScoringMode) {
            return GameRefused::scoringUnknown()->getMessage();
        }

        try {
            $game->configure($mode, 'no' !== $betting);
        } catch (GameRefused $refusal) {
            return \sprintf('%s : %s', $game->getName(), $refusal->getMessage());
        }

        $this->entityManager->flush();

        return null;
    }

    public function retire(Event $event, Uuid $gameId): void
    {
        $game = $this->games->find($gameId);

        if ($game instanceof Game && $game->getEvent()->getId()->equals($event->getId())) {
            ($this->retire)($game);
        }
    }

    public function takeOverTheOlympiadeGames(Event $event): int
    {
        return $this->takeOver($event, \array_map(
            static fn (array $entry): array => $entry + ['scoring' => null, 'bets' => true],
            StarterCatalogue::games(),
        ));
    }

    public function takeOverTheChristmasGames(Event $event): int
    {
        return $this->takeOver($event, \array_map(
            static fn (array $entry): array => $entry + ['format' => GameFormat::Team],
            ChristmasCatalogue::games(),
        ));
    }

    /**
     * Des jeux de départ entrent au catalogue. Ceux qui y sont déjà ne
     * bougent pas ; ceux qu'on avait retirés reviennent.
     *
     * @param list<array{name: string, material: string, rules: string, win: string, format: GameFormat, minutes: int, scoring: ?ScoringMode, bets: bool}> $entries
     */
    private function takeOver(Event $event, array $entries): int
    {
        $inCatalogue = \array_map(static fn (Game $game): string => $game->getName(), $this->games->catalogue($event));
        $retired = [];

        foreach ($this->games->retired($event) as $game) {
            $retired[$game->getName()] = $game;
        }

        $count = 0;

        foreach ($entries as $entry) {
            if (\in_array($entry['name'], $inCatalogue, true)) {
                continue;
            }

            // Un jeu retiré garde son nom, que `uniq_game_game_name` réserve :
            // il revient par l'approbation, comme la remise du desk.
            if (isset($retired[$entry['name']])) {
                ($this->approve)($retired[$entry['name']]);
                ++$count;
                continue;
            }

            $game = new Game($event, $entry['name'], $entry['material'], $entry['rules'], $entry['win'], $entry['format'], $entry['minutes']);

            // Une entrée réglée l'est dès son arrivée : son mode de score et
            // ses paris (#298). Les autres gardent ceux d'un jeu neuf.
            if (null !== $entry['scoring']) {
                $game->configure($entry['scoring'], $entry['bets']);
            }

            $game->approve();
            $this->entityManager->persist($game);
            ++$count;
        }

        $this->entityManager->flush();

        return $count;
    }
}
