<?php

declare(strict_types=1);

namespace App\Module\Games\Service;

use App\Module\Core\Domain\ParticipantStatus;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Games\Domain\Ballot;
use App\Module\Games\Domain\BallotEntry;
use App\Module\Games\Domain\Exception\VoteRefused;
use App\Module\Games\Entity\Game;
use App\Module\Games\Entity\Vote;
use App\Module\Games\Event\VoteCast;
use App\Module\Games\Repository\GameRepository;
use App\Module\Games\Repository\VoteRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Déposer un bulletin, ou le refaire (MVP-23, doc/03-flow-partie.md §7).
 *
 * Les gardes, dans l'ordre où elles ont du sens pour celui qui les lit :
 * es-tu encore là, le scrutin est-il ouvert, n'est-ce pas ton jeu, et ce jeu
 * est-il au vote. C'est l'ordre de `Betting\Service\PlaceBet`, et pour la
 * même raison : le premier refus est celui qu'on montre, alors il doit être
 * le plus juste. « Ce n'est pas ton jeu » avant « ce jeu n'est pas au vote » :
 * les deux sont vrais du jeu qu'on parraine, seul le premier l'explique.
 *
 * Le bulletin se **réécrit entier** — les lignes du votant sont effacées puis
 * reposées. Deux contraintes d'unicité l'exigent : un rang ne se donne qu'une
 * fois, un jeu ne se classe qu'une fois, et échanger deux rangs en place les
 * violerait. L'append-only est la règle du livre de comptes, pas du bulletin.
 *
 * Le tout sous **verrou pessimiste de la phase**. C'est ce qui ferme la course
 * du bulletin posté à la seconde où le commissaire clôture : la transaction du
 * votant attend la fermeture, relit la phase close, et refuse — sans quoi un
 * vote serait écrit après le dépouillement, et compterait au classement des
 * créateurs sans avoir compté à l'élection.
 */
final readonly class CastVote
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private VoteRepository $votes,
        private GameRepository $games,
        private BallotBox $ballots,
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * @param array<int, string> $gameIds les jeux choisis par emplacement, du
     *                                    meilleur au troisième
     */
    public function __invoke(Phase $phase, Participant $voter, array $gameIds): void
    {
        $ballot = Ballot::of($gameIds);

        $this->entityManager->wrapInTransaction(function (EntityManagerInterface $entityManager) use ($phase, $voter, $ballot): void {
            $entityManager->lock($phase, LockMode::PESSIMISTIC_WRITE);
            $entityManager->refresh($phase);

            if (ParticipantStatus::Active !== $voter->getStatus()) {
                throw VoteRefused::participantInactive();
            }

            if (PhaseKind::Vote !== $phase->getKind() || !$phase->isActive()) {
                throw VoteRefused::noOpenBallot();
            }

            $votable = $this->votableById($phase);

            $this->votes->clearBallotOf($phase, $voter);

            foreach ($ballot->entries() as $entry) {
                $entityManager->persist(new Vote($phase, $voter, $this->chosen($votable, $entry, $voter), $entry->rank));
            }

            $entityManager->flush();
        });

        $this->bus->dispatch(new VoteCast(
            $phase->getEvent()->getId(),
            $phase->getId(),
            $voter->getId(),
            \count($ballot->entries()),
        ));
    }

    /**
     * @param array<string, Game> $votable
     */
    private function chosen(array $votable, BallotEntry $entry, Participant $voter): Game
    {
        $game = $votable[$entry->gameId] ?? throw $this->refusal($entry, $voter);

        if ($game->isOwnedBy($voter)) {
            throw VoteRefused::ownGame($game->getName());
        }

        return $game;
    }

    /**
     * Un jeu hors du scrutin peut être le sien — un jeu d'équipe qu'on
     * parraine, présenté au scrutin des duels. On le nomme quand on le peut :
     * « ce n'est pas soumis à ce vote » laisserait chercher.
     */
    private function refusal(BallotEntry $entry, Participant $voter): VoteRefused
    {
        $game = Uuid::isValid($entry->gameId) ? $this->games->find(Uuid::fromString($entry->gameId)) : null;

        return $game instanceof Game && $game->isOwnedBy($voter)
            ? VoteRefused::ownGame($game->getName())
            : VoteRefused::gameOutOfScope();
    }

    /**
     * Les jeux de ce scrutin, par identifiant. Le sien y reste : c'est
     * `chosen()` qui le refuse, avec le message qui le dit.
     *
     * @return array<string, Game>
     */
    private function votableById(Phase $phase): array
    {
        $votable = [];

        foreach ($this->ballots->votableGames($phase) as $game) {
            $votable[$game->getId()->toRfc4122()] = $game;
        }

        return $votable;
    }
}
