<?php

declare(strict_types=1);

namespace App\Module\Duels\EventListener;

use App\Module\Core\Entity\Participant;
use App\Module\Core\Event\ParticipantWithdrawn;
use App\Module\Duels\Repository\DuelRepository;
use App\Module\Duels\Service\CancelDuel;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Le forfait emporte les duels du joueur qui restent à jouer (MVP-19).
 *
 * Ils sont **annulés**, et l'on ne fabrique aucun bye à l'adversaire : un bye
 * est un duel à part entière, il consommerait le bye unique auquel l'adversaire
 * a droit (doc/08-appariement-suisse.md §4) et ne lui rapporterait aucun point.
 * L'adversaire se retrouve simplement sans duel ce tour-ci — ce qu'est un bye
 * en pratique, sans ses effets de bord. C'est un écart assumé à
 * doc/02-base-de-donnees.md §4 et doc/08 §6, signalé sur l'issue.
 *
 * Les tours suivants se règlent d'eux-mêmes : l'appariement ne retient que les
 * joueurs `active`.
 *
 * Le classement n'est pas rejoué ici, et c'est voulu : un duel annulé n'a
 * jamais donné de point, donc le forfait ne déplace aucune ligne au moment où
 * il est prononcé. Ce qui compte, c'est que le forfaitaire reste **classé** aux
 * recalculs suivants, quand ses adversaires d'hier continueront à marquer :
 * `RecomputeRanking::classified()` reprend pour cela tous les porteurs d'une
 * ligne de cache, faute de quoi la sienne resterait figée sur le rang d'un
 * joueur encore en piste.
 */
#[AsMessageHandler]
final readonly class OnParticipantWithdrawn
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private DuelRepository $duels,
        private CancelDuel $cancelDuel,
    ) {
    }

    public function __invoke(ParticipantWithdrawn $withdrawn): void
    {
        $participant = $this->entityManager->find(Participant::class, $withdrawn->participantId);

        if (!$participant instanceof Participant) {
            return;
        }

        foreach ($this->duels->unplayedOf($participant) as $duel) {
            ($this->cancelDuel)($duel, \sprintf('Forfait de %s.', $withdrawn->nickname));
        }
    }
}
