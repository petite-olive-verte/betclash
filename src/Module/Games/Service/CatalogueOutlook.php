<?php

declare(strict_types=1);

namespace App\Module\Games\Service;

use App\Module\Core\Entity\Event;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Games\Entity\Game;
use App\Module\Games\Repository\GameRepository;

/**
 * Ce que le catalogue promet de samedi, avant le lancement (MVP-23b, #98).
 *
 * Un tour = un jeu (#99), et un jeu donne le round-robin de ses joueurs
 * (#123) : le catalogue borne les **jeux**, et c'est l'effectif qui dit combien
 * de tours chacun demande. Ce service ne refuse rien — `GenerateRound` s'en
 * charge le jour J — il montre les nombres là où le commissaire peut encore
 * ajouter un jeu.
 *
 * Il vit dans un service et non dans le contrôleur parce que c'est une règle et
 * non une mise en forme (doc/01-architecture.md §3.3), et dans Games plutôt que
 * dans Duels parce qu'il ne lit que le catalogue.
 */
final readonly class CatalogueOutlook
{
    public function __construct(
        private GameRepository $games,
        private ParticipantRepository $participants,
    ) {
    }

    public function of(Event $event): CatalogueReading
    {
        $duelGames = \array_filter(
            $this->games->catalogue($event),
            static fn (Game $game): bool => $game->getFormat()->fitsDuel(),
        );

        // Les joueurs, et non le lobby : un spectateur parie et vote, il ne
        // prend pas de terrain. C'est la même population que celle dont
        // l'appariement tire ses duels, donc la phrase se referme.
        $players = \count($this->participants->players($event));

        return new CatalogueReading(
            \count($duelGames),
            $players,
            \intdiv($players, 2),
            CatalogueReading::roundsPerGame($players),
        );
    }
}
