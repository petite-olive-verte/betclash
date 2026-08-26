<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

use App\Module\Duels\Domain\Exception\InvalidPairingInput;

/**
 * Ce dont l'appariement a besoin pour composer un tour
 * (doc/08-appariement-suisse.md §2) : qui joue, qui s'est déjà rencontré, qui
 * a déjà joué quel jeu, combien de terrains offre chaque jeu, qui a déjà eu un
 * bye — et le seed qui rend le tirage reproductible.
 *
 * L'historique porte sur **toute** l'édition, pas sur le seul tour précédent :
 * les contraintes « jamais le même adversaire » et « jamais le même jeu » sont
 * valables du premier tour au dernier.
 */
final readonly class PairingInput
{
    /** @var array<string, int> jeu du catalogue => nombre de terrains */
    public array $gameCapacity;

    /**
     * @param list<Standing>              $standings     les joueurs actifs, dans n'importe quel ordre : l'appariement les trie
     * @param array<string, list<string>> $pastOpponents joueur => adversaires déjà rencontrés
     * @param array<string, list<string>> $pastGames     joueur => jeux déjà joués
     * @param array<string, int>          $gameCapacity  jeu du catalogue => nombre de terrains
     * @param list<string>                $pastByes      joueurs déjà passés par un bye
     */
    public function __construct(
        public array $standings,
        array $gameCapacity,
        public array $pastOpponents = [],
        public array $pastGames = [],
        public array $pastByes = [],
        public int $seed = 0,
    ) {
        // Les clés viennent d'ailleurs : on les ramène à des chaînes une fois
        // pour toutes, plutôt que de s'en méfier à chaque lecture.
        $this->gameCapacity = \array_combine(
            \array_map(\strval(...), \array_keys($gameCapacity)),
            \array_values($gameCapacity),
        );

        $seen = [];
        foreach ($standings as $standing) {
            if (isset($seen[$standing->participantId])) {
                throw new InvalidPairingInput(\sprintf('Le joueur « %s » figure deux fois au classement.', $standing->participantId));
            }
            $seen[$standing->participantId] = true;
        }

        if ([] === $gameCapacity) {
            throw new InvalidPairingInput('Un tour se joue sur un catalogue, et celui-ci est vide.');
        }

        foreach ($this->gameCapacity as $gameId => $capacity) {
            if ($capacity < 1) {
                throw new InvalidPairingInput(\sprintf('Le jeu « %s » n\'offre aucun terrain (%d).', $gameId, $capacity));
            }
        }
    }

    /**
     * Les adversaires déjà rencontrés par ce joueur.
     *
     * @return list<string>
     */
    public function opponentsOf(string $participantId): array
    {
        return $this->pastOpponents[$participantId] ?? [];
    }

    /**
     * Les jeux déjà joués par ce joueur.
     *
     * @return list<string>
     */
    public function gamesOf(string $participantId): array
    {
        return $this->pastGames[$participantId] ?? [];
    }

    /** Le nombre de terrains offerts par le catalogue entier. */
    public function totalTables(): int
    {
        return \array_sum($this->gameCapacity);
    }
}
