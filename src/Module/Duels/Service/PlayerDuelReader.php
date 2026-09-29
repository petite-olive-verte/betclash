<?php

declare(strict_types=1);

namespace App\Module\Duels\Service;

use App\Module\Core\Entity\Participant;
use App\Module\Duels\Contract\PlayerDuel;
use App\Module\Duels\Contract\PlayerDuelReaderInterface;
use App\Module\Duels\Domain\DuelFocus;
use App\Module\Duels\Domain\DuelStatus;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Repository\DuelRepository;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Shared\Config\BetclashConfig;

/**
 * Le duel d'un joueur, tourné de son côté (MVP-16).
 *
 * Deux gestes : la règle de `DuelFocus` choisit lequel de ses duels prend son
 * écran, puis le duel se retourne — ce qui est le camp A en base devient
 * « toi » ou « lui » selon qui regarde.
 *
 * La prime de duel gagné est lue dans la configuration de l'édition plutôt que
 * dans le livre de comptes : c'est le même nombre, et l'écran n'a pas à
 * traverser la frontière de Betting pour l'annoncer
 * (doc/01-architecture.md §3.4).
 */
final readonly class PlayerDuelReader implements PlayerDuelReaderInterface
{
    public function __construct(
        private DuelRepository $duels,
        private CatalogueReaderInterface $catalogue,
        private BetclashConfig $config,
    ) {
    }

    public function duelOf(Participant $participant): ?PlayerDuel
    {
        $duel = DuelFocus::of($this->duels->forPlayer($participant), $participant);

        if (!$duel instanceof Duel) {
            return null;
        }

        $mine = $duel->getParticipantA()->getId()->equals($participant->getId());
        $opponent = $mine ? $duel->getParticipantB() : $duel->getParticipantA();
        $legs = $mine ? $duel->getScoreA() : $duel->getScoreB();
        $opponentLegs = $mine ? $duel->getScoreB() : $duel->getScoreA();
        $won = $duel->getWinner()?->getId()->equals($participant->getId()) ?? false;

        return new PlayerDuel(
            $duel->getStatus(),
            $duel->getRound()->getNumber(),
            $participant->getAvatar(),
            $opponent?->getNickname(),
            $opponent?->getAvatar(),
            $this->gameName($duel),
            $duel->getPosition(),
            $legs,
            $opponentLegs,
            $duel->getLegsToWin(),
            $won,
            $mine ? $duel->getPointsA() : $duel->getPointsB(),
            // Le terrain ne verse qu'au vainqueur, et seulement une fois le
            // verdict rendu (doc/10-securite.md §2).
            // Le terrain ne verse rien à qui tient le joker, même vainqueur :
            // « ni point, ni jeton » (#135).
            $won && !$duel->holdsJoker($participant) && DuelStatus::Settled === $duel->getStatus()
                ? $this->config->betting->rewards->duelWon
                : 0,
            $duel->holdsJoker($participant),
            $opponent instanceof Participant && $duel->holdsJoker($opponent),
        );
    }

    /**
     * Le nom du jeu, tel que Games le laisse lire. Un duel joker en porte un
     * comme les autres ; un jeu retiré du catalogue après coup n'en a plus, et
     * l'écran s'en passe plutôt que d'inventer un libellé.
     */
    private function gameName(Duel $duel): ?string
    {
        $gameId = $duel->getGameId();

        if (null === $gameId) {
            return null;
        }

        foreach ($this->catalogue->forDuels($duel->getEvent()) as $game) {
            if ($game->id->equals($gameId)) {
                return $game->name;
            }
        }

        return null;
    }
}
