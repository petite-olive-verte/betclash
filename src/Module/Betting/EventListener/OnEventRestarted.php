<?php

declare(strict_types=1);

namespace App\Module\Betting\EventListener;

use App\Module\Betting\Service\CreditStartingTokens;
use App\Module\Core\Entity\Event;
use App\Module\Core\Event\EventRestarted;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * La partie relancée rend à chacun sa cagnotte de départ (#147).
 *
 * Rien n'est reporté de la partie d'avant, et rien n'est retiré du livre de
 * comptes : les écritures de l'ancienne restent où elles sont, dans une partie
 * archivée que plus aucune lecture n'interroge — tout est partitionné par
 * évènement (doc/02-base-de-donnees.md §1).
 *
 * `ParticipantJoined` aurait crédité les mêmes jetons sans une ligne de code,
 * mais aurait aussi réveillé la poussée du lobby : autant de fragments temps
 * réel que de joueurs, sur un topic auquel personne n'est encore abonné, et
 * sur le chemin du geste du commissaire.
 */
#[AsMessageHandler]
final readonly class OnEventRestarted
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private CreditStartingTokens $credit,
    ) {
    }

    public function __invoke(EventRestarted $restart): void
    {
        $event = $this->entityManager->find(Event::class, $restart->eventId);

        if (!$event instanceof Event) {
            return;
        }

        foreach ($event->getParticipants() as $participant) {
            ($this->credit)($participant);
        }
    }
}
