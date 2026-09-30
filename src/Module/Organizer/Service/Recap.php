<?php

declare(strict_types=1);

namespace App\Module\Organizer\Service;

use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Domain\StaffRole;
use App\Module\Core\Entity\Event;
use App\Module\Games\Contract\CatalogueEditorInterface;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Module\Organizer\Domain\EventDates;
use App\Module\Organizer\Domain\GamesMode;
use App\Module\Organizer\Domain\PhasePlan;
use App\Module\Organizer\Domain\SetupStep;

/**
 * L'étape 6 de l'assistant, « Tout est prêt » (#175) : une ligne par étape,
 * et ce qui manque encore avant d'ouvrir le lobby.
 */
final readonly class Recap
{
    public function __construct(
        private EventSetup $setup,
        private CatalogueEditorInterface $catalogue,
        private StaffTeam $team,
        private CatalogueReaderInterface $reader,
    ) {
    }

    /**
     * @return list<array{label: string, value: string, step: SetupStep}>
     */
    public function lines(Event $event): array
    {
        $rules = $event->getRules();
        $programme = $this->setup->programmeOf($event);
        $games = $this->catalogue->games($event);
        $members = $this->team->of($event);
        $commissioners = 1 + \count(\array_filter($members, static fn ($member): bool => StaffRole::Commissioner === $member->getRole()));
        $scorekeepers = \count($members) + 1 - $commissioners;

        return [
            ['label' => 'Évènement', 'step' => SetupStep::Event, 'value' => \implode(' · ', \array_filter(
                [
                    $event->getName(),
                    $event->getEdition(),
                    EventDates::describe($event->getStartsAt(), $event->getEndsAt(), $event->getTimezone()),
                    $event->getVenue(),
                ],
                static fn (?string $part): bool => null !== $part && '' !== $part,
            ))],
            ['label' => 'Format', 'step' => SetupStep::Format, 'value' => \implode(' · ', \array_map(
                static fn (PhasePlan $phase): string => $phase->label,
                $programme->phases,
            ))],
            ['label' => 'Points', 'step' => SetupStep::Scoring, 'value' => \sprintf(
                '%s · match arrangé %d',
                \implode(' / ', $rules->duels->points),
                $rules->duels->fixedMatchPenalty,
            )],
            ['label' => 'Jetons', 'step' => SetupStep::Scoring, 'value' => \sprintf(
                '%d au départ · plafond %d %% par duel',
                $rules->betting->startingTokens,
                (int) \round($rules->betting->maxStakeRatio * 100),
            )],
            ['label' => 'Jeux', 'step' => SetupStep::Games, 'value' => \sprintf(
                '%s · %d au catalogue',
                GamesMode::Players === $this->setup->gamesModeOf($event) ? 'proposés par les joueurs · vote du meilleur jeu' : 'liste de l\'organisateur',
                \count($games),
            )],
            ['label' => 'Organisation', 'step' => SetupStep::Staff, 'value' => \sprintf(
                '%d commissaire%s · %d greffier%s',
                $commissioners,
                $commissioners > 1 ? 's' : '',
                $scorekeepers,
                $scorekeepers > 1 ? 's' : '',
            )],
        ];
    }

    /**
     * Ce qui empêche d'ouvrir le lobby. Quand l'organisateur choisit la liste,
     * une phase de duels sans jeu de duel, ou de matchs sans jeu d'équipe,
     * n'aurait pas un seul tour à jouer. Quand les joueurs proposent, leurs
     * jeux arrivent au desk pendant le lobby : rien ne manque encore, et le
     * lancement dira ce qu'il lui faut.
     *
     * @return list<string>
     */
    public function missing(Event $event): array
    {
        if (GamesMode::Players === $this->setup->gamesModeOf($event)) {
            return [];
        }

        $missing = [];

        if ($event->hasPhase(PhaseKind::Duels) && [] === $this->reader->forDuels($event)) {
            $missing[] = 'Au moins un jeu de duel au catalogue : sans lui, les duels n\'ont pas un tour à jouer.';
        }

        if ($event->hasPhase(PhaseKind::TeamMatches) && [] === $this->reader->forTeams($event)) {
            $missing[] = 'Au moins un jeu d\'équipe au catalogue : sans lui, les matchs d\'équipe n\'ont pas un tour à jouer.';
        }

        return $missing;
    }
}
