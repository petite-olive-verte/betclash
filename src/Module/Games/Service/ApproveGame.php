<?php

declare(strict_types=1);

namespace App\Module\Games\Service;

use App\Module\Core\Domain\EventStatus;
use App\Module\Games\Domain\Exception\GameRefused;
use App\Module\Games\Domain\GameStatus;
use App\Module\Games\Entity\Game;
use App\Module\Games\Event\GameApproved;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Retenir un jeu au catalogue (MVP-23, doc/03-flow-partie.md §7).
 *
 * Celui qui l'a proposé en devient le parrain — `Game::approve()` recopie
 * l'un dans l'autre, comme doc/02-base-de-donnees.md §7 le prescrit. Ce que
 * la validation vaut en jetons est l'affaire de Betting, qui écoute
 * l'annonce : Games ne touche pas au livre de comptes
 * (doc/01-architecture.md §3.4).
 *
 * Rejouable : un jeu déjà retenu n'est pas revalidé, mais l'annonce repart —
 * c'est la clé d'idempotence de la prime qui empêche le second versement, et
 * elle seule.
 *
 * **Une garde d'état, contrairement à `ComposeTeams`** qui annonce « aucune
 * garde de phase » pour un `Team` portant lui aussi `event_id` et pas de
 * `phase_id` (MVP-23b, #98). Ce qui les sépare n'est pas le rattachement,
 * c'est le livre de comptes : composer une équipe tard n'écrit rien, tandis
 * qu'approuver un jeu parrainé tard verse 10 jetons dans une économie déjà
 * lancée, et déplace le catalogue sous l'appariement — qui y puise ses jeux —
 * et sous un scrutin peut-être ouvert, dont le dépouillement recompte depuis
 * le catalogue retenu (ADR-016).
 *
 * La garde vit ici pour qu'elle ne dépende pas de l'écran par lequel on passe.
 * Ses appelants la pré-vérifient quand même, pour en donner un message lisible
 * **avant** d'avoir rien écrit : `doc/03-flow-partie.md` §1 ne gèle pas le
 * catalogue de lui-même — il n'y a que ce ticket pour le faire.
 */
final readonly class ApproveGame
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(Game $game): void
    {
        if (EventStatus::Open !== $game->getEvent()->getStatus()) {
            throw GameRefused::catalogueClosed($game->getEvent()->getStatus());
        }

        if (GameStatus::Approved !== $game->getStatus()) {
            $game->approve();
            $this->entityManager->flush();
        }

        $this->bus->dispatch(new GameApproved(
            $game->getEvent()->getId(),
            $game->getId(),
            $game->getName(),
            $game->getSponsor()?->getId(),
        ));
    }
}
