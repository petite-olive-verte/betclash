<?php

declare(strict_types=1);

namespace App\Module\Duels\Service;

use App\Module\Core\Entity\Participant;
use App\Module\Duels\Domain\DuelStatus;
use App\Module\Duels\Domain\Verdict;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Event\DuelSettled;
use App\Module\Duels\Event\DuelStarted;
use App\Shared\Config\BetclashConfig;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Le geste du greffier : une manche pour un joueur (MVP-14,
 * doc/03-flow-partie.md §3.1).
 *
 * Trois choses peuvent en découler, dans cet ordre :
 *
 * 1. si le duel était seulement annoncé, il **démarre** — c'est ce qui ferme
 *    le marché, du côté de Betting ;
 * 2. la manche s'écrit et le score se recompte ;
 * 3. si le format est atteint, le duel se **règle** : les points du barème se
 *    figent, et le verdict part vers les jetons et le classement.
 *
 * L'écriture tient dans une transaction ; les évènements ne partent qu'après
 * le commit (doc/01-architecture.md §4.2). Un règlement de marché qui échoue
 * ne doit pas défaire un duel qui a bien eu lieu.
 */
final readonly class RecordLeg
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private BetclashConfig $config,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(Duel $duel, Participant $winner, ?Participant $recordedBy = null): Duel
    {
        $started = false;
        $settled = false;

        $this->entityManager->wrapInTransaction(function () use ($duel, $winner, $recordedBy, &$started, &$settled): void {
            if (DuelStatus::Announced === $duel->getStatus()) {
                $duel->start();
                $started = true;
            }

            $duel->recordLeg($winner, $recordedBy);

            if ($duel->isDecided()) {
                $scale = Verdict::of($duel->getScoreA(), $duel->getScoreB(), $this->config->duels);
                $duel->settle($scale->pointsA, $scale->pointsB);
                $settled = true;
            }

            $duel->getRound()->follow();
            $this->entityManager->flush();
        });

        if ($started) {
            $this->bus->dispatch(new DuelStarted($duel->getId(), $duel->getEvent()->getId()));
        }

        if ($settled) {
            $this->bus->dispatch($this->verdict($duel));
        }

        return $duel;
    }

    private function verdict(Duel $duel): DuelSettled
    {
        $winner = $duel->getWinner();
        $aWon = $winner?->getId()->equals($duel->getParticipantA()->getId()) ?? false;

        \assert(null !== $winner && null !== $duel->getParticipantB());

        return new DuelSettled(
            $duel->getId(),
            $duel->getEvent()->getId(),
            $winner->getId(),
            ($aWon ? $duel->getParticipantB() : $duel->getParticipantA())->getId(),
            $aWon ? $duel->getScoreA() : $duel->getScoreB(),
            $aWon ? $duel->getScoreB() : $duel->getScoreA(),
            $aWon ? $duel->getPointsA() : $duel->getPointsB(),
            $aWon ? $duel->getPointsB() : $duel->getPointsA(),
        );
    }
}
