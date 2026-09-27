<?php

declare(strict_types=1);

namespace App\Module\Core\EventListener;

use App\Module\Core\Domain\MasterView;
use App\Module\Core\Entity\Event;
use App\Module\Core\Service\ProjectScreen;
use App\Module\Duels\Event\DuelStarted;
use App\Module\Duels\Event\RoundPublished;
use App\Module\Teams\Event\TeamMatchStarted;
use App\Module\Teams\Event\TeamsFormed;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * Un moment du programme s'ouvre : le mur le montre (MVP-18b, #97).
 *
 * À la partie de test du 26 septembre 2026, un duel se jouait et le
 * vidéoprojecteur montrait encore le lobby. Le mur ne doit pas dépendre de ce
 * que le commissaire pense à cliquer : le jour de l'Olympiade, il a les
 * phases, les tours, la saisie et les litiges sur les bras.
 *
 * C'est le frère de `OnRoomMoved`, et ils ne font pas le même geste : celui-là
 * **rafraîchit** la vue courante quand la partie bouge dessous, celui-ci
 * **décide** laquelle. Deux responsabilités, deux classes.
 *
 * Il passe par `ProjectScreen`, donc par le chemin du desk : la vue est écrite
 * sur la partie — un vidéoprojecteur qui redémarre la retrouve — puis annoncée
 * par `MasterScreenChanged`, que le publieur du mur traduit en fragment
 * Mercure (doc/01-architecture.md §4.2, doc/07-temps-reel.md §3).
 */
final readonly class OnMomentOpened
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ProjectScreen $projector,
    ) {
    }

    /** Un tour publié : la salle veut lire qui joue contre qui, et à quelles cotes. */
    #[AsMessageHandler]
    public function onRoundPublished(RoundPublished $published): void
    {
        $this->project($published->eventId, MasterView::Round);
    }

    /**
     * Le coup d'envoi d'un duel : la salle veut le score en grand.
     *
     * Le mur suit **le duel du moment**, épingle défaite. Le fait n'est qu'un
     * déclencheur, pas un argument : c'est `MasterDuelFocus` qui élit le duel
     * projeté, comme depuis MVP-18. Et l'épingle est un choix manuel, posé
     * depuis l'onglet « Écran » : elle tient donc jusqu'au moment suivant,
     * comme tout choix manuel. La garder collante laisserait le mur basculer
     * tout seul, à chaque coup d'envoi, sur un duel **réglé** épinglé une
     * heure plus tôt — la règle d'élection honore une épingle tant que le duel
     * est projetable, et un duel réglé l'est.
     *
     * `priority: -100` est une assurance d'ordre, pas une dépendance : Betting
     * ferme le guichet sur le même fait, et passer après lui évite de pousser
     * une vue aux cotes encore vivantes, corrigée l'instant d'après par la
     * republication de `LegRecorded`. La correction du ticket n'en dépend pas.
     */
    #[AsMessageHandler(priority: -100)]
    public function onDuelStarted(DuelStarted $started): void
    {
        $event = $this->find($started->eventId);

        if (!$event instanceof Event || $event->followsTheDuelOfTheMoment()) {
            return;
        }

        $this->projector->follow($event, null);
    }

    /**
     * Les équipes viennent de naître : la salle veut voir les camps.
     *
     * `TeamsFormed`, et non `TeamsComposed` : celui-là part aussi quand un
     * joueur change de colonne, et sortir un absent à 15 h ramènerait le mur
     * sur les équipes en plein match d'équipe.
     */
    #[AsMessageHandler]
    public function onTeamsFormed(TeamsFormed $formed): void
    {
        $this->project($formed->eventId, MasterView::Draft);
    }

    /**
     * Le coup d'envoi d'un match d'équipe : la vue phare du dimanche
     * après-midi.
     *
     * Rien à épingler ici — il ne se joue qu'un match à la fois, et
     * `TeamMatchFocus` élit celui du moment. `priority: -100` pour la même
     * assurance d'ordre que le duel : Betting ferme le guichet sur ce fait.
     */
    #[AsMessageHandler(priority: -100)]
    public function onTeamMatchStarted(TeamMatchStarted $started): void
    {
        $this->project($started->eventId, MasterView::TeamMatch);
    }

    /**
     * Poser la vue, sauf si c'est déjà celle qui est au mur : `OnRoomMoved`
     * rafraîchit déjà la vue courante sur le même fait, et republier deux fois
     * la même chose ne dit rien de plus à la salle. L'épingle n'est pas touchée
     * ici — seul le coup d'envoi d'un duel la défait.
     */
    private function project(Uuid $eventId, MasterView $view): void
    {
        $event = $this->find($eventId);

        if (!$event instanceof Event || $event->projects($view)) {
            return;
        }

        ($this->projector)($event, $view);
    }

    private function find(Uuid $eventId): ?Event
    {
        return $this->entityManager->find(Event::class, $eventId);
    }
}
