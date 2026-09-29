<?php

declare(strict_types=1);

namespace App\Module\Core\Service;

use App\Module\Core\Domain\MasterView;
use App\Module\Core\Domain\Theme;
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

    /** Le même geste, côté dimanche : s'accrocher à ce match-ci. */
    public function followMatch(Event $event, ?Uuid $matchId): void
    {
        $event->followMatch($matchId);
        $this->announce($event);
    }

    /**
     * Rendre le mur à la file : l'accroche tombe, la vue reste.
     *
     * C'est « Duel suivant », et ce n'est pas un choix de vue. Si le
     * commissaire a posé le classement entre-temps, relâcher le verdict ne
     * doit pas lui reprendre le mur (ADR-030).
     *
     * Le duel relâché est **nommé**, et le geste ne fait rien si le mur est
     * accroché ailleurs : une fiche restée ouverte, un second desk ou un
     * double appui ne volent pas le mur à un verdict plus frais. Rien n'est
     * annoncé quand rien n'a bougé.
     */
    public function releaseDuel(Event $event, Uuid $duelId): void
    {
        if (!$event->isFocusedOnDuel($duelId)) {
            return;
        }

        $event->releaseDuel();
        $this->announce($event);
    }

    /** Le même geste, côté dimanche : « Match suivant ». */
    public function releaseMatch(Event $event, Uuid $matchId): void
    {
        if (!$event->isFocusedOnMatch($matchId)) {
            return;
        }

        $event->releaseMatch();
        $this->announce($event);
    }

    /**
     * Forcer le mode du mur, ou le rendre à l'heure de la partie avec `null`
     * (#139).
     *
     * Même paire de gestes que pour la vue : écrit sur la partie pour survivre
     * au redémarrage du vidéoprojecteur, annoncé pour que le mur déjà projeté
     * n'attende pas un rechargement.
     */
    public function forceTheme(Event $event, ?Theme $theme): void
    {
        $event->forceMasterTheme($theme);
        $this->announce($event);
    }

    private function announce(Event $event): void
    {
        $this->entityManager->flush();

        $this->bus->dispatch(new MasterScreenChanged($event->getId()));
    }
}
