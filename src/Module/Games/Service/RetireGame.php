<?php

declare(strict_types=1);

namespace App\Module\Games\Service;

use App\Module\Core\Domain\EventStatus;
use App\Module\Games\Domain\Exception\GameRefused;
use App\Module\Games\Domain\GameStatus;
use App\Module\Games\Entity\Game;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Sortir un jeu du catalogue, avant le lancement (MVP-23b, #98).
 *
 * Le pendant d'`ApproveGame`, et gardé par le même état pour la même raison —
 * mais celle-ci pèse plus lourd dans ce sens : un retrait enlève des terrains
 * à l'appariement, qui refuse un tour dès que la somme des capacités ne couvre
 * plus les duels, et il sort le jeu de la portée d'un scrutin, dont le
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
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function __invoke(Game $game): void
    {
        if (EventStatus::Open !== $game->getEvent()->getStatus()) {
            throw GameRefused::catalogueClosed($game->getEvent()->getStatus());
        }

        if (GameStatus::Retired === $game->getStatus()) {
            return;
        }

        $game->retire();
        $this->entityManager->flush();
    }
}
