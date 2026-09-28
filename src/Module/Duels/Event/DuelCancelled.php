<?php

declare(strict_types=1);

namespace App\Module\Duels\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Le commissaire a arrêté un duel (doc/03-flow-partie.md §3.1).
 *
 * Betting l'écoute pour rendre les mises ; les écrans, pour dire aux joueurs
 * ce qui vient de se passer. Le `reason` voyage avec, parce qu'une annulation
 * muette ressemble à une panne.
 *
 * `replay` est l'intention annoncée à la salle — « remettez-vous en place » —
 * et non un ordre donné au code : aucun duel n'est recréé ici.
 */
final readonly class DuelCancelled
{
    public function __construct(
        public Uuid $duelId,
        public Uuid $eventId,
        public string $reason,
        public bool $replay,
        /**
         * Le vainqueur d'avant, quand le duel était réglé : Betting s'en sert
         * pour reprendre le gain de terrain (MVP-26). Nul le reste du temps —
         * un duel arrêté en route n'a versé aucune prime.
         */
        public ?Uuid $previousWinnerId = null,
    ) {
    }
}
