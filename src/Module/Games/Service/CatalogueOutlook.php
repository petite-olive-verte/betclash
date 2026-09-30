<?php

declare(strict_types=1);

namespace App\Module\Games\Service;

use App\Module\Core\Entity\Event;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Games\Domain\GameFormat;
use App\Module\Games\Entity\Game;
use App\Module\Games\Repository\GameRepository;

/**
 * Ce que le catalogue promet de samedi, avant le lancement (MVP-23b, #98).
 *
 * Un tour = un jeu (#99), et un jeu donne un seul tour (#133) : le catalogue
 * borne les **jeux**, et donc les tours. Ce service ne refuse rien —
 * `GenerateRound` s'en charge le jour J — il montre les nombres là où le
 * commissaire peut encore ajouter un jeu.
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
            static fn (Game $game): bool => GameFormat::Duel === $game->getFormat(),
        );

        // Les joueurs, et non le lobby : un spectateur parie et vote, il ne
        // prend pas de terrain. C'est la même population que celle dont
        // l'appariement tire ses duels, donc la phrase se referme.
        $players = \count($this->participants->players($event));

        return new CatalogueReading(
            \count($duelGames),
            $players,
            // Le tour porte autant de duels que le cercle a de places, la place
            // vide comprise : elle est pourvue depuis #135, et le duel joker
            // qui en sort se joue et se parie comme les autres.
            (int) \ceil($players / 2),
        );
    }
}
