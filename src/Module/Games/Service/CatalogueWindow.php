<?php

declare(strict_types=1);

namespace App\Module\Games\Service;

use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Domain\PhaseStatus;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Phase;
use App\Module\Games\Domain\Exception\GameRefused;
use App\Module\Games\Domain\GameFormat;
use App\Module\Teams\Contract\TeamRoundReaderInterface;

/**
 * Quand le catalogue se modifie, et pour quel format (#98, #148, ADR-017,
 * ADR-029).
 *
 * Deux fenêtres. Avant le lancement, tout s'ajoute, se retire et se remet.
 * Le dimanche, un jeu au format « équipe » le peut encore, tant que la phase
 * des matchs d'équipe est active et qu'aucun tour d'équipes n'est publié. Un
 * jeu qui se joue en duel reste figé depuis le lancement : il est l'entrée de
 * l'appariement du samedi et la portée de son scrutin.
 *
 * La règle vit ici pour que les trois services qui touchent au catalogue
 * posent la même question, et que l'écran la pose avec eux.
 */
final readonly class CatalogueWindow
{
    public function __construct(private TeamRoundReaderInterface $teamRounds)
    {
    }

    /** Un jeu de ce format peut-il bouger maintenant ? */
    public function isOpenFor(Event $event, GameFormat $format): bool
    {
        return null === $this->refusal($event, $format);
    }

    /**
     * Pourquoi un jeu de ce format ne bouge pas, avec les mots du refus. Nul
     * quand il peut bouger. L'écran l'affiche à la place du formulaire.
     */
    public function obstacleFor(Event $event, GameFormat $format): ?string
    {
        return $this->refusal($event, $format)?->getMessage();
    }

    public function refuseUnlessOpenFor(Event $event, GameFormat $format): void
    {
        $refusal = $this->refusal($event, $format);

        if ($refusal instanceof GameRefused) {
            throw $refusal;
        }
    }

    private function refusal(Event $event, GameFormat $format): ?GameRefused
    {
        // Un brouillon se remplit dans l'assistant de l'organisateur (#173),
        // une partie ouverte au desk : tant qu'elle n'est pas lancée, le
        // catalogue bouge librement.
        if (\in_array($event->getStatus(), [EventStatus::Draft, EventStatus::Open], true)) {
            return null;
        }

        if (EventStatus::Running !== $event->getStatus()) {
            return GameRefused::catalogueClosed($event->getStatus());
        }

        $sunday = $this->sunday($event);

        if (PhaseStatus::Active !== $sunday?->getStatus()) {
            return GameFormat::Team === $format && PhaseStatus::Pending === $sunday?->getStatus()
                ? GameRefused::teamCatalogueNotOpenYet($event->playsDuels())
                : GameRefused::catalogueClosed($event->getStatus());
        }

        if (GameFormat::Team !== $format) {
            return GameRefused::duelCatalogueClosed();
        }

        return $this->teamRounds->hasPublishedRound($event) ? GameRefused::teamRoundPublished() : null;
    }

    private function sunday(Event $event): ?Phase
    {
        foreach ($event->getPhases() as $phase) {
            if (PhaseKind::TeamMatches === $phase->getKind()) {
                return $phase;
            }
        }

        return null;
    }
}
