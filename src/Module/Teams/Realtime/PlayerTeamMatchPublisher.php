<?php

declare(strict_types=1);

namespace App\Module\Teams\Realtime;

use App\Module\Betting\Contract\MarketLocatorInterface;
use App\Module\Core\Domain\PlayerFocus;
use App\Module\Core\Entity\Event;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Duels\Contract\PlayerDuelReaderInterface;
use App\Module\Teams\Contract\PlayerTeamMatchReaderInterface;
use App\Module\Teams\Domain\TeamMatchFocus;
use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Event\TeamMatchAnnounced;
use App\Module\Teams\Event\TeamMatchCancelled;
use App\Module\Teams\Event\TeamMatchScoreChanged;
use App\Module\Teams\Repository\TeamMatchRepository;
use App\Shared\Realtime\Publish;
use App\Shared\Realtime\Topic;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * « Ton match » arrive tout seul sur le téléphone (MVP-22,
 * doc/07-temps-reel.md §3).
 *
 * La carte est **orientée** — mon équipe d'un côté, l'adversaire de l'autre,
 * et « tu es public » pour qui ne joue pas ce match. Elle ne peut donc pas
 * voyager sur un canal public : elle part sur le canal privé de chaque
 * participant, comme `Duels\Realtime\PlayerDuelPublisher` le fait déjà pour le
 * duel du samedi. C'est le prix de l'orientation, et il se paie une fois par
 * téléphone à chaque manche — la salle tient dans une trentaine.
 *
 * Ce qui part porte les **deux** emplacements de tête, arbitrés par la règle
 * de Core comme la page les arbitre : sans le second, un téléphone resté
 * ouvert depuis samedi garderait le verdict de son duel au-dessus du match du
 * jour.
 *
 * Trois moments la déclenchent : la **manche saisie**, qui démarre le match,
 * fait bouger le score puis rend le verdict ; l'**annulation**, qui fait
 * passer la salle au match suivant ; et l'**annonce**, mais seulement celle du
 * match que la règle élit. Un tour d'équipes en annonce plusieurs d'un coup,
 * et des salves identiques ne diraient pas plusieurs choses.
 */
final readonly class PlayerTeamMatchPublisher
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TeamMatchRepository $matches,
        private ParticipantRepository $participants,
        private PlayerTeamMatchReaderInterface $reader,
        private PlayerDuelReaderInterface $duels,
        private MarketLocatorInterface $markets,
        private Publish $publish,
    ) {
    }

    #[AsMessageHandler]
    public function onTeamMatchAnnounced(TeamMatchAnnounced $announced): void
    {
        $event = $this->entityManager->find(Event::class, $announced->eventId);

        if (!$event instanceof Event) {
            return;
        }

        $elected = TeamMatchFocus::of($this->matches->ofEvent($event), $event->getMasterFocusMatchId());

        if ($elected instanceof TeamMatch && $elected->getId()->equals($announced->teamMatchId)) {
            $this->push($event);
        }
    }

    #[AsMessageHandler]
    public function onTeamMatchScoreChanged(TeamMatchScoreChanged $recorded): void
    {
        $this->pushTo($recorded->eventId);
    }

    #[AsMessageHandler]
    public function onTeamMatchCancelled(TeamMatchCancelled $cancelled): void
    {
        $this->pushTo($cancelled->eventId);
    }

    private function pushTo(Uuid $eventId): void
    {
        $event = $this->entityManager->find(Event::class, $eventId);

        if ($event instanceof Event) {
            $this->push($event);
        }
    }

    /**
     * À tous les téléphones de la partie : les deux camps jouent, et tout le
     * reste de la salle est le public de ce match (doc/12-glossaire.md,
     * « Rotation »). Les uns comme les autres ont une carte à recevoir.
     *
     * L'adresse du marché, elle, est la même pour tous : elle se demande une
     * fois, pas trente.
     */
    private function push(Event $event): void
    {
        $market = null;
        $elected = TeamMatchFocus::of($this->matches->ofEvent($event), $event->getMasterFocusMatchId());

        if ($elected instanceof TeamMatch) {
            $id = $elected->getId()->toRfc4122();
            $market = $this->markets->marketsOfTeamMatches($event, [$id])[$id] ?? null;
        }

        foreach ($this->participants->lobby($event) as $participant) {
            $teamMatch = $this->reader->matchOf($participant);
            $duel = $this->duels->duelOf($participant);

            $this->publish->stream(
                Topic::participant($event->getId(), $participant->getId()),
                'realtime/_player-team-match.html.twig',
                [
                    'event' => $event,
                    'teamMatch' => $teamMatch,
                    'teamMarket' => $market,
                    'duel' => PlayerFocus::keepsDuel($duel, $teamMatch) ? $duel : null,
                ],
            );
        }
    }
}
