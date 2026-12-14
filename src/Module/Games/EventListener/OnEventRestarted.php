<?php

declare(strict_types=1);

namespace App\Module\Games\EventListener;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Event\EventRestarted;
use App\Module\Games\Domain\GameStatus;
use App\Module\Games\Entity\Game;
use App\Module\Games\Repository\GameRepository;
use App\Module\Games\Service\ApproveGame;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * La partie relancée retrouve son catalogue (#147).
 *
 * Core ne va pas écrire dans `game_game` (doc/01-architecture.md §3.4) : c'est
 * Games qui recopie ses jeux, et lui seul.
 *
 * **Les jeux proposés et retenus, et eux seuls.** Un jeu refusé ou retiré n'est
 * pas le catalogue, et l'entité n'offre aucun moyen de reproduire ces deux
 * états sans réécrire leur date d'arbitrage. Le commissaire qui avait refusé un
 * jeu ne se le voit donc pas reproposer.
 *
 * **Le proposeur est remappé** sur son homologue, retrouvé par sa clé de
 * pseudo : elle est la même de part et d'autre, et c'est le seul pont dont
 * Games ait besoin. Sans ce remappage, la prime irait à un participant d'une
 * autre partie, et le livre de comptes refuse une écriture qui sort de
 * l'évènement de son participant.
 *
 * **La prime de parrainage repart**, par le service de validation et non par
 * l'entité seule : c'est l'annonce qui paie, et l'entité n'annonce rien. La
 * partie neuve étant `open`, la fenêtre du catalogue ne refuse pas (ADR-017).
 * La clé d'idempotence porte l'identifiant du jeu, neuf : aucun double
 * versement. Un parrain rouvre donc la partie neuve dans la position qui était
 * la sienne au coup d'envoi de la première.
 */
#[AsMessageHandler]
final readonly class OnEventRestarted
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private GameRepository $games,
        private ApproveGame $approve,
    ) {
    }

    public function __invoke(EventRestarted $restart): void
    {
        $previous = $this->entityManager->find(Event::class, $restart->previousEventId);
        $event = $this->entityManager->find(Event::class, $restart->eventId);

        if (!$previous instanceof Event || !$event instanceof Event) {
            return;
        }

        foreach ($this->games->proposedAndApproved($previous) as $game) {
            $this->carryOver($event, $game, GameStatus::Approved === $game->getStatus());
        }
    }

    private function carryOver(Event $event, Game $game, bool $approved): void
    {
        $copy = new Game(
            $event,
            $game->getName(),
            $game->getMaterial(),
            $game->getRules(),
            $game->getWinCondition(),
            $game->getFormat(),
            $game->getLegDurationMin(),
            $this->counterpartOf($event, $game->getProposedBy()),
        );
        // Le mode de score et les paris voyagent avec le jeu (#276) : la
        // soirée de test relancée pour la vraie garde ses jeux sans paris.
        $copy->configure($game->getScoring(), $game->opensBets());

        $this->entityManager->persist($copy);
        $this->entityManager->flush();

        if ($approved) {
            ($this->approve)($copy);
        }
    }

    /**
     * Le même joueur, dans la partie neuve. Sa clé de pseudo est le pont : elle
     * ne change pas d'une partie à l'autre, et elle porte l'unicité.
     */
    private function counterpartOf(Event $event, ?Participant $proposedBy): ?Participant
    {
        if (!$proposedBy instanceof Participant) {
            return null;
        }

        $key = $proposedBy->getNicknameKey();

        foreach ($event->getParticipants() as $candidate) {
            if ($candidate->getNicknameKey() === $key) {
                return $candidate;
            }
        }

        return null;
    }
}
