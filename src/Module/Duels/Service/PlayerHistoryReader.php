<?php

declare(strict_types=1);

namespace App\Module\Duels\Service;

use App\Module\Core\Entity\Participant;
use App\Module\Duels\Contract\PlayedDuel;
use App\Module\Duels\Contract\PlayerHistoryReaderInterface;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Repository\DuelRepository;

/**
 * Mes duels, tournés de mon côté (MVP-17).
 *
 * Le retournement est celui de `PlayerDuelReader` : ce qui est le camp A en
 * base devient « moi » ou « lui » selon qui regarde. La fiche « Moi » n'a pas
 * à se demander de quel côté elle est.
 *
 * Les annulés n'y sont pas : `DuelRepository::forPlayer` les écarte, et un
 * duel qui n'a pas eu lieu n'explique aucun point.
 */
final readonly class PlayerHistoryReader implements PlayerHistoryReaderInterface
{
    public function __construct(private DuelRepository $duels)
    {
    }

    public function historyOf(Participant $participant): array
    {
        return \array_map(
            static function (Duel $duel) use ($participant): PlayedDuel {
                $mine = $duel->getParticipantA()->getId()->equals($participant->getId());
                $opponent = $mine ? $duel->getParticipantB() : $duel->getParticipantA();

                return new PlayedDuel(
                    $duel->getRound()->getNumber(),
                    $duel->getStatus(),
                    $opponent?->getNickname(),
                    $mine ? $duel->getScoreA() : $duel->getScoreB(),
                    $mine ? $duel->getScoreB() : $duel->getScoreA(),
                    $mine ? $duel->getPointsA() : $duel->getPointsB(),
                    $duel->getWinner()?->getId()->equals($participant->getId()) ?? false,
                    $duel->holdsJoker($participant),
                    $opponent instanceof Participant && $duel->holdsJoker($opponent),
                );
            },
            $this->duels->forPlayer($participant),
        );
    }
}
