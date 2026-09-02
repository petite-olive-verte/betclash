<?php

declare(strict_types=1);

namespace App\Module\Core\Service;

use App\Module\Core\Domain\MasterView;
use App\Module\Core\Entity\Event;
use App\Module\Core\Event\MasterScreenChanged;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Poser la vue du mur (MVP-18).
 *
 * Deux gestes, indissociables : l'écrire sur la partie, pour que le mur la
 * retrouve après un redémarrage du vidéoprojecteur, et annoncer le changement,
 * pour que le mur n'attende pas un rechargement.
 *
 * Le service n'appelle aucun publieur : il **dispatche**, et la diffusion
 * reste un effet de bord découplé d'un évènement de domaine
 * (doc/01-architecture.md §4.2). Une vue écrite sans être annoncée laisserait
 * le mur en arrière ; une vue poussée sans être écrite disparaîtrait au
 * premier rechargement.
 */
final readonly class ProjectScreen
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
    ) {
    }

    /** Poser la vue projetée, sans toucher au duel épinglé. */
    public function __invoke(Event $event, MasterView $view): void
    {
        $event->project($view);
        $this->announce($event);
    }

    /** Suivre ce duel-ci — ou, avec `null`, celui du moment. */
    public function follow(Event $event, ?Uuid $duelId): void
    {
        $event->follow($duelId);
        $this->announce($event);
    }

    private function announce(Event $event): void
    {
        $this->entityManager->flush();

        $this->bus->dispatch(new MasterScreenChanged($event->getId()));
    }
}
