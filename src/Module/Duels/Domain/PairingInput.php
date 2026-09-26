<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

use App\Module\Duels\Domain\Exception\InvalidPairingInput;

/**
 * Ce dont l'appariement a besoin pour composer un tour
 * (doc/08-appariement-suisse.md §2) : qui joue, qui s'est déjà rencontré, qui a
 * déjà eu un bye — et le seed qui rend le tirage reproductible.
 *
 * Le catalogue n'y est plus : depuis MVP-13b (#99), le jeu appartient au
 * **tour** et c'est le desk qui le choisit. L'appariement ne désigne que des
 * adversaires, et il n'a donc rien à savoir des jeux.
 *
 * L'historique porte sur **toute** l'édition, pas sur le seul tour précédent :
 * la contrainte « jamais le même adversaire » est valable du premier tour au
 * dernier.
 */
final readonly class PairingInput
{
    /**
     * @param list<Standing>              $standings     les joueurs actifs, dans n'importe quel ordre : l'appariement les trie
     * @param array<string, list<string>> $pastOpponents joueur => adversaires déjà rencontrés
     * @param list<string>                $pastByes      joueurs déjà passés par un bye
     */
    public function __construct(
        public array $standings,
        public array $pastOpponents = [],
        public array $pastByes = [],
        public int $seed = 0,
    ) {
        $seen = [];
        foreach ($standings as $standing) {
            if (isset($seen[$standing->participantId])) {
                throw new InvalidPairingInput(\sprintf('Le joueur « %s » figure deux fois au classement.', $standing->participantId));
            }
            $seen[$standing->participantId] = true;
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
}
