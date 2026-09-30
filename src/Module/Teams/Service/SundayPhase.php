<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Core\Domain\Launch;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Domain\PhaseStatus;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Phase;
use App\Module\Teams\Domain\Exception\InvalidTeamRound;

/**
 * La phase qui porte les tours d'équipes, et ce qui empêche d'y toucher (#148).
 *
 * Générer et publier posent la même question, donc elle n'a qu'une réponse,
 * ici. La phase doit être **active**, ce qui est plus strict que
 * `Duels\Service\PublishRound`, qui accepte une phase encore au programme. Les
 * équipes se saisissent le samedi soir : publier sur une phase qui n'est pas
 * ouverte laisserait les guichets ouverts toute la nuit.
 *
 * Une phase close ne rouvre rien non plus. Ses matchs en suspens viennent
 * d'être annulés par la clôture, et rien ne repasserait annuler ceux qu'on
 * poserait après.
 */
final readonly class SundayPhase
{
    /**
     * Ce qui empêche le geste, dans l'ordre où le commissaire doit
     * l'apprendre : la partie non lancée d'abord, qui explique tout le reste.
     */
    public function obstacle(Event $event, string $gesture): ?string
    {
        $obstacle = Launch::obstacle($event->getStatus(), $gesture);

        if (null !== $obstacle) {
            return $obstacle;
        }

        $phase = $this->of($event);

        if (!$phase instanceof Phase) {
            return 'Le programme de cette partie ne compte aucune phase de matchs d\'équipe.';
        }

        return match ($phase->getStatus()) {
            PhaseStatus::Active => null,
            PhaseStatus::Closed => \sprintf('La phase « %s » est close : on n\'y publie plus de tour.', $phase->getLabel()),
            default => \sprintf('La phase « %s » n\'est pas ouverte : ouvre-la depuis la direction avant %s.', $phase->getLabel(), $gesture),
        };
    }

    /** La phase ouverte, ou le refus qui dit pourquoi elle ne l'est pas. */
    public function refuseUnlessOpen(Event $event, string $gesture): Phase
    {
        $obstacle = $this->obstacle($event, $gesture);
        $phase = $this->of($event);

        if (null !== $obstacle || !$phase instanceof Phase) {
            throw new InvalidTeamRound($obstacle ?? '');
        }

        return $phase;
    }

    private function of(Event $event): ?Phase
    {
        foreach ($event->getPhases() as $phase) {
            if (PhaseKind::TeamMatches === $phase->getKind()) {
                return $phase;
            }
        }

        return null;
    }
}
