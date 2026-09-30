<?php

declare(strict_types=1);

namespace App\Module\Games\Service;

use App\Module\Games\Domain\GameStatus;
use App\Module\Games\Entity\Game;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Sortir un jeu du catalogue, avant le lancement, ou un jeu d'équipe le
 * dimanche avant le premier tour d'équipes (MVP-23b, #98, #148).
 *
 * Le pendant d'`ApproveGame`, et gardé par la même fenêtre pour la même raison —
 * mais celle-ci pèse plus lourd dans ce sens : depuis #99, un jeu retiré est un
 * **tour de moins** au samedi, et il sort de la portée d'un scrutin, dont le
 * dépouillement recompte depuis le catalogue retenu (ADR-016). Retirer un jeu
 * pendant une phase `vote` perdrait donc, sans rien dire, les voix déjà
 * déposées sur lui.
 *
 * Aucun évènement de domaine : le catalogue n'est pas au mur, et personne
 * n'écoute un retrait. Rien au livre de comptes non plus — la prime versée au
 * parrain lui reste, le livre étant append-only.
 *
 * Rejouable : un jeu déjà retiré ressort tel quel, sans que sa date de
 * décision soit réécrite.
 */
final readonly class RetireGame
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private CatalogueWindow $window,
    ) {
    }

    public function __invoke(Game $game): void
    {
        $this->window->refuseUnlessOpenFor($game->getEvent(), $game->getFormat());

        if (GameStatus::Retired === $game->getStatus()) {
            return;
        }

        $game->retire();
        $this->entityManager->flush();
    }
}
