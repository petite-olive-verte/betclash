<?php

declare(strict_types=1);

namespace App\Module\Core\EventListener;

use App\Module\Core\Event\EventPhaseChanged;
use App\Module\Core\Event\MasterScreenChanged;
use App\Module\Duels\Event\IndividualRankingUpdated;
use App\Module\Duels\Event\LegRecorded;
use App\Module\Duels\Event\RoundPublished;
use App\Module\Games\Event\VoteCast;
use App\Module\Teams\Event\SloganVoteCast;
use App\Module\Teams\Event\SloganWritten;
use App\Module\Teams\Event\TeamBattleAnnounced;
use App\Module\Teams\Event\TeamBattleCancelled;
use App\Module\Teams\Event\TeamBattleSettled;
use App\Module\Teams\Event\TeamMatchCancelled;
use App\Module\Teams\Event\TeamMatchScoreChanged;
use App\Module\Teams\Event\TeamRankingUpdated;
use App\Module\Teams\Event\TeamsComposed;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * La partie bouge sous le mur (MVP-18).
 *
 * Neuf faits changent ce que le vidéoprojecteur devrait montrer, et aucun d'eux
 * ne sait qu'un mur existe : un tour publié remplit la grille, une manche
 * saisie fait bouger le score géant, un classement recalculé change les dix
 * lignes projetées, une équipe composée remplit une colonne du draft (MVP-20),
 * et le dimanche, une manche de match d'équipe puis le classement par équipe
 * qui la suit (MVP-21), l'annulation d'un match, qui fait passer le mur
 * au suivant plutôt que de l'y laisser (MVP-22), enfin un bulletin déposé et
 * le programme qui avance, pour le vote du meilleur jeu.
 *
 * Ce listener n'est que le traducteur : il ne publie rien, il redit ces faits
 * dans le vocabulaire de Core. C'est ce qui laisse `Realtime\MasterPublisher`
 * n'écouter que les évènements de Core, comme doc/07-temps-reel.md §3 le
 * demande de chaque publieur. Écouter les évènements d'un autre module depuis
 * un `EventListener` est en revanche la voie normale — c'est déjà ce que fait
 * `Betting\EventListener\OnDuelStarted` (doc/01-architecture.md §3.4).
 *
 * Il **rafraîchit** la vue courante, et ne la choisit jamais : décider laquelle
 * le mur montre est le geste de son frère `OnMomentOpened` (MVP-18b, ADR-020),
 * sur quatre de ces faits. Deux responsabilités, deux classes.
 *
 * Des faits **rares**, choisis pour ça. Les cotes bougent des centaines de
 * fois dans un week-end et ont leur propre canal, chirurgical.
 *
 * Le verdict passe par `IndividualRankingUpdated` et non par `DuelSettled` :
 * c'est le seul des deux qui soit levé **après** l'écriture du classement.
 * Écouter le verdict lui-même, ce serait risquer de projeter les points
 * d'avant, l'ordre des handlers n'étant garanti par rien.
 */
final readonly class OnRoomMoved
{
    public function __construct(private MessageBusInterface $bus)
    {
    }

    #[AsMessageHandler]
    public function onRoundPublished(RoundPublished $published): void
    {
        $this->announce($published->eventId);
    }

    #[AsMessageHandler]
    public function onLegRecorded(LegRecorded $recorded): void
    {
        $this->announce($recorded->eventId);
    }

    #[AsMessageHandler]
    public function onIndividualRankingUpdated(IndividualRankingUpdated $updated): void
    {
        $this->announce($updated->eventId);
    }

    #[AsMessageHandler]
    public function onTeamsComposed(TeamsComposed $composed): void
    {
        $this->announce($composed->eventId);
    }

    #[AsMessageHandler]
    public function onTeamMatchScoreChanged(TeamMatchScoreChanged $recorded): void
    {
        $this->announce($recorded->eventId);
    }

    /** Une bataille annoncée ou réglée (#278) : le mur et les téléphones la suivent. */
    #[AsMessageHandler]
    public function onTeamBattleAnnounced(TeamBattleAnnounced $announced): void
    {
        $this->announce($announced->eventId);
    }

    /** Un slogan déposé (#279) : le mur coche l'équipe. */
    #[AsMessageHandler]
    public function onSloganWritten(SloganWritten $written): void
    {
        $this->announce($written->eventId);
    }

    /** Un bulletin du vote du slogan (#280) : le mur recompte les votants. */
    #[AsMessageHandler]
    public function onSloganVoteCast(SloganVoteCast $cast): void
    {
        $this->announce($cast->eventId);
    }

    #[AsMessageHandler]
    public function onTeamBattleSettled(TeamBattleSettled $settled): void
    {
        $this->announce($settled->eventId);
    }

    #[AsMessageHandler]
    public function onTeamBattleCancelled(TeamBattleCancelled $cancelled): void
    {
        $this->announce($cancelled->eventId);
    }

    #[AsMessageHandler]
    public function onTeamMatchCancelled(TeamMatchCancelled $cancelled): void
    {
        $this->announce($cancelled->eventId);
    }

    /**
     * Le classement par équipe, et non le verdict du match : c'est le seul des
     * deux qui soit levé **après** l'écriture du classement. C'est déjà la
     * raison qui fait passer les duels par `IndividualRankingUpdated`.
     */
    #[AsMessageHandler]
    public function onTeamRankingUpdated(TeamRankingUpdated $updated): void
    {
        $this->announce($updated->eventId);
    }

    /**
     * Un bulletin déposé : le compteur de votants du mur avance. Le compteur
     * seul — la vue ne dit pas qui mène tant que le scrutin est ouvert.
     */
    #[AsMessageHandler]
    public function onVoteCast(VoteCast $cast): void
    {
        $this->announce($cast->eventId);
    }

    /**
     * Le programme avance : la fermeture du vote change la vue qui montrait
     * les jeux en lice, et la cérémonie qui s'ouvre se calcule. Tout se relit
     * depuis des lignes déjà écrites : l'ordre des handlers sur ce fait n'y
     * change rien.
     */
    #[AsMessageHandler]
    public function onEventPhaseChanged(EventPhaseChanged $changed): void
    {
        $this->announce($changed->eventId);
    }

    private function announce(Uuid $eventId): void
    {
        $this->bus->dispatch(new MasterScreenChanged($eventId));
    }
}
