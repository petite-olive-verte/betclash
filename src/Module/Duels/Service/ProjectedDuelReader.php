<?php

declare(strict_types=1);

namespace App\Module\Duels\Service;

use App\Module\Core\Entity\Event;
use App\Module\Duels\Contract\ProjectedDuel;
use App\Module\Duels\Contract\ProjectedDuelReaderInterface;
use App\Module\Duels\Domain\MasterDuelFocus;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Repository\RoundRepository;
use App\Module\Games\Contract\CatalogueReaderInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Le duel projeté au mur, aplati pour sortir de Duels (MVP-18).
 *
 * Le service charge, la règle de domaine élit : il ne sait rien de l'ordre
 * dans lequel les duels méritent l'écran, et c'est ce qui permet de vérifier
 * cet ordre sans base.
 */
final readonly class ProjectedDuelReader implements ProjectedDuelReaderInterface
{
    public function __construct(
        private RoundRepository $rounds,
        private CatalogueReaderInterface $catalogue,
    ) {
    }

    public function projected(Event $event, ?Uuid $pinned): ?ProjectedDuel
    {
        $duels = [];

        foreach ($this->rounds->of($event) as $round) {
            foreach ($round->getDuels() as $duel) {
                $duels[] = $duel;
            }
        }

        $duel = MasterDuelFocus::of($duels, $pinned);

        return $duel instanceof Duel ? $this->flatten($event, $duel) : null;
    }

    private function flatten(Event $event, Duel $duel): ProjectedDuel
    {
        // Le camp B existe toujours ici : la règle d'élection écarte les lignes
        // d'avant #135, seules à n'en pas avoir. Un duel joker, lui, se projette
        // comme un autre.
        $opponent = $duel->getParticipantB();
        \assert(null !== $opponent);

        return new ProjectedDuel(
            $duel->getId()->toRfc4122(),
            $duel->getStatus(),
            $duel->getRound()->getNumber(),
            $duel->getParticipantA()->getId()->toRfc4122(),
            $duel->getParticipantA()->getNickname(),
            $duel->getParticipantA()->getAvatar(),
            $opponent->getId()->toRfc4122(),
            $opponent->getNickname(),
            $opponent->getAvatar(),
            $this->gameName($event, $duel),
            $duel->getPosition(),
            $duel->getScoreA(),
            $duel->getScoreB(),
            $duel->getWinner()?->getId()->toRfc4122(),
            $duel->getPointsA(),
            $duel->getPointsB(),
            $duel->getJoker()?->getId()->toRfc4122(),
        );
    }

    /**
     * Un jeu retiré du catalogue après coup n'a plus de nom, et le mur s'en
     * passe plutôt que d'inventer un libellé.
     */
    private function gameName(Event $event, Duel $duel): ?string
    {
        $wanted = $duel->getGameId()?->toRfc4122();

        if (null === $wanted) {
            return null;
        }

        foreach ($this->catalogue->forDuels($event) as $game) {
            if ($game->id->toRfc4122() === $wanted) {
                return $game->name;
            }
        }

        return null;
    }
}
