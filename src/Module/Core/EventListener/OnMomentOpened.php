<?php

declare(strict_types=1);

namespace App\Module\Core\EventListener;

use App\Module\Core\Domain\MasterView;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Event\EventPhaseChanged;
use App\Module\Core\Service\ProjectScreen;
use App\Module\Duels\Event\DuelSettled;
use App\Module\Duels\Event\DuelStarted;
use App\Module\Duels\Event\RoundPublished;
use App\Module\Teams\Contract\ProjectedTeamMatchReaderInterface;
use App\Module\Teams\Event\TeamBattleAnnounced;
use App\Module\Teams\Event\TeamBattleSettled;
use App\Module\Teams\Event\TeamMatchBetsOpened;
use App\Module\Teams\Event\TeamMatchSettled;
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
        private ProjectedTeamMatchReaderInterface $battles,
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
     * Un score confirmé : la salle veut lire qui a gagné, et avoir le temps
     * de le lire.
     *
     * C'est le cinquième fait, celui qu'ADR-020 n'avait pas (ADR-030). Il pose
     * la vue **et** l'accroche, en une écriture : sans l'accroche, le duel
     * réglé laisserait aussitôt la place au duel annoncé suivant, et la salle
     * ne verrait jamais le vainqueur. Le mur reste dessus jusqu'à « Duel
     * suivant », ou jusqu'au coup d'envoi qui suit.
     *
     * L'accroche partage son emplacement avec l'épingle du commissaire, et le
     * dernier écrivain gagne : un fait postérieur à son choix reprend le mur,
     * un choix postérieur au fait le reprend (ADR-020 item 2).
     *
     * `priority: 100` place ce geste **devant** les écouteurs qui republient
     * le mur sur le même verdict — le règlement du marché, puis le classement.
     * Posée après eux, l'accroche laisserait passer une republication qui
     * montre le duel suivant : le défaut qu'on corrige, en plus court.
     */
    #[AsMessageHandler(priority: 100)]
    public function onDuelSettled(DuelSettled $settled): void
    {
        $event = $this->find($settled->eventId);

        if ($event instanceof Event) {
            $this->projector->follow($event, $settled->duelId);
        }
    }

    /** Le même fait, côté dimanche. */
    #[AsMessageHandler(priority: 100)]
    public function onTeamMatchSettled(TeamMatchSettled $settled): void
    {
        $event = $this->find($settled->eventId);

        if ($event instanceof Event) {
            $this->projector->followMatch($event, $settled->teamMatchId);
        }
    }

    /**
     * Une bataille publiée (#278) prend le mur quand plus aucun match n'est à
     * jouer : le mur suit alors le moment, et le moment, c'est elle. Un match
     * encore en jeu garde l'écran ; la bataille viendra par la même règle à
     * son verdict.
     */
    #[AsMessageHandler(priority: -100)]
    public function onTeamBattleAnnounced(TeamBattleAnnounced $announced): void
    {
        $event = $this->find($announced->eventId);

        if (!$event instanceof Event || $event->followsTheMatchOfTheMoment() || null === $this->battles->battle($event)) {
            return;
        }

        $this->projector->followMatch($event, null);
    }

    /**
     * Son verdict garde le mur, le survivant à l'écran, comme le verdict d'un
     * match (ADR-030) : « Match suivant » au desk, ou le coup d'envoi suivant,
     * le rend.
     */
    #[AsMessageHandler(priority: 100)]
    public function onTeamBattleSettled(TeamBattleSettled $settled): void
    {
        $event = $this->find($settled->eventId);

        if ($event instanceof Event) {
            $this->projector->followMatch($event, $settled->teamBattleId);
        }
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
        // Pendant les slogans (#279), le mur coche les équipes qui ont déposé :
        // les former ne le ramène pas au draft.
        if (PhaseKind::Slogans === $this->find($formed->eventId)?->getActivePhase()?->getKind()) {
            return;
        }

        $this->project($formed->eventId, MasterView::Draft);
    }

    /**
     * Le coup d'envoi d'un match d'équipe : la vue phare du dimanche
     * après-midi.
     *
     * Le mur suit **le match du moment**, accroche défaite — exactement le
     * geste du samedi. C'est le filet du greffier qui n'a pas appuyé sur
     * « Match suivant » : sans lui, la salle resterait sur un verdict pendant
     * qu'un match se joue (ADR-030). La vue et l'accroche se posent en une
     * seule écriture, donc une seule republication.
     *
     * `priority: -100` pour la même assurance d'ordre que le duel : Betting
     * ferme le guichet sur ce fait.
     */
    #[AsMessageHandler(priority: -100)]
    public function onTeamMatchStarted(TeamMatchStarted $started): void
    {
        $event = $this->find($started->eventId);

        if (!$event instanceof Event || $event->followsTheMatchOfTheMoment()) {
            return;
        }

        $this->projector->followMatch($event, null);
    }

    /**
     * Le moment des paris d'un match (#294) : le mur s'accroche à ce match,
     * guichet ouvert, pour que la salle parie depuis ses téléphones. La vue et
     * l'accroche se posent en une seule écriture.
     *
     * `priority: -100` : Betting ouvre le marché sur ce fait, avant que le mur
     * ne se repeigne avec lui.
     */
    #[AsMessageHandler(priority: -100)]
    public function onTeamMatchBetsOpened(TeamMatchBetsOpened $opened): void
    {
        $event = $this->find($opened->eventId);

        if ($event instanceof Event) {
            $this->projector->followMatch($event, $opened->teamMatchId);
        }
    }

    /**
     * Le vote du meilleur jeu s'ouvre : la salle veut voir les jeux en lice.
     * La remise des prix s'ouvre : elle veut la cérémonie, et le commissaire
     * n'a plus qu'à révéler les titres (#255).
     *
     * Ces deux phases seules : les autres ont leur propre fait, plus précis —
     * un tour publié, des équipes formées. Le vote et la cérémonie n'en ont
     * pas d'autre que leur ouverture.
     */
    #[AsMessageHandler]
    public function onEventPhaseChanged(EventPhaseChanged $changed): void
    {
        if (null === $changed->nextPhaseId) {
            return;
        }

        $phase = $this->entityManager->find(Phase::class, $changed->nextPhaseId);

        $view = match ($phase instanceof Phase ? $phase->getKind() : null) {
            PhaseKind::Slogans => MasterView::Slogans,
            PhaseKind::Vote => MasterView::Vote,
            PhaseKind::SloganVote => MasterView::SloganVote,
            PhaseKind::Ceremony => MasterView::Ceremony,
            default => null,
        };

        if ($view instanceof MasterView) {
            $this->project($changed->eventId, $view);
        }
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
