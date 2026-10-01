<?php

declare(strict_types=1);

namespace App\Module\Duels\Service;

use App\Module\Core\Entity\Participant;
use App\Module\Duels\Domain\Exception\InvalidDuel;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Event\PlayerCheckedIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * « Je suis là » (#185, artboard « Joueur · Ton duel annoncé ») : le joueur se
 * signale à sa table, et le greffier sait qui il peut appeler.
 */
final readonly class CheckIn
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * @throws InvalidDuel si le duel n'est pas le sien, ou a déjà commencé
     */
    public function __invoke(Duel $duel, Participant $player): void
    {
        if ($duel->isReady($player)) {
            return;
        }

        $duel->checkIn($player);
        $this->entityManager->flush();

        $this->bus->dispatch(new PlayerCheckedIn($duel->getId(), $duel->getEvent()->getId(), $player->getId()));
    }
}
