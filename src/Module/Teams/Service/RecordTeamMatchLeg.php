<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Core\Entity\Participant;
use App\Module\Teams\Domain\TeamMatchStatus;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Event\TeamMatchLegRecorded;
use App\Module\Teams\Event\TeamMatchSettled;
use App\Module\Teams\Event\TeamMatchStarted;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Le geste du greffier sur un match d'équipe : une manche pour l'une des deux
 * (MVP-21, doc/03-flow-partie.md §6).
 *
 * C'est le pendant de `Duels\Service\RecordLeg`, et il enchaîne les mêmes
 * trois choses :
 *
 * 1. si le match n'était qu'annoncé, il **démarre** — c'est ce qui ferme le
 *    guichet, du côté de Betting ;
 * 2. la manche s'écrit et le score se recompte ;
 * 3. si le format est atteint, le match se **règle** : l'équipe qui mène
 *    l'emporte, et le verdict part vers les jetons et le classement.
 *
 * L'écriture tient dans une transaction ; les évènements ne partent qu'après
 * le commit (doc/01-architecture.md §4.2). Un règlement de marché qui échoue
 * ne doit pas défaire un match qui a bien eu lieu.
 */
final readonly class RecordTeamMatchLeg
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(TeamMatch $match, Team $winner, ?Participant $recordedBy = null): TeamMatch
    {
        $started = false;
        $settled = false;

        $this->entityManager->wrapInTransaction(function () use ($match, $winner, $recordedBy, &$started, &$settled): void {
            if (TeamMatchStatus::Announced === $match->getStatus()) {
                $match->start();
                $started = true;
            }

            $match->recordLeg($winner, $recordedBy);

            if ($match->isDecided()) {
                $match->settle();
                $settled = true;
            }

            $this->entityManager->flush();
        });

        if ($started) {
            $this->bus->dispatch(new TeamMatchStarted($match->getId(), $match->getEvent()->getId()));
        }

        if ($settled) {
            $this->bus->dispatch($this->verdict($match));
        }

        // En dernier, et quoi qu'il soit arrivé : le score a bougé, et les
        // écrans qui suivent ce match le lisent. Après le verdict, pour que ce
        // qui est poussé porte déjà le résultat.
        $this->bus->dispatch(new TeamMatchLegRecorded($match->getId(), $match->getEvent()->getId()));

        return $match;
    }

    private function verdict(TeamMatch $match): TeamMatchSettled
    {
        $winner = $match->getWinner();
        \assert($winner instanceof Team);

        $winnerIsA = $winner->getId()->equals($match->getTeamA()->getId());

        return new TeamMatchSettled(
            $match->getId(),
            $match->getEvent()->getId(),
            $winner->getId(),
            $winner->getName(),
            ($winnerIsA ? $match->getTeamB() : $match->getTeamA())->getId(),
            $winnerIsA ? $match->getScoreA() : $match->getScoreB(),
            $winnerIsA ? $match->getScoreB() : $match->getScoreA(),
        );
    }
}
