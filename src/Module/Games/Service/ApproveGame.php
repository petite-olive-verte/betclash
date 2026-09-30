<?php

declare(strict_types=1);

namespace App\Module\Games\Service;

use App\Module\Core\Entity\Participant;
use App\Module\Games\Domain\Exception\GameRefused;
use App\Module\Games\Domain\GameStatus;
use App\Module\Games\Entity\Game;
use App\Module\Games\Event\GameApproved;
use App\Module\Games\Repository\GameRepository;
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
 * **avant** d'avoir rien écrit. Elle s'ouvre le dimanche pour les seuls jeux
 * d'équipe, tant qu'aucun tour d'équipes n'est publié, et le parrain d'un jeu
 * ajouté alors touche sa prime comme un autre (#148, ADR-029) : c'est
 * `CatalogueWindow` qui le dit.
 */
final readonly class ApproveGame
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
        private CatalogueWindow $window,
        private GameRepository $games,
    ) {
    }

    public function __invoke(Game $game): void
    {
        $this->window->refuseUnlessOpenFor($game->getEvent(), $game->getFormat());

        if (GameStatus::Approved !== $game->getStatus()) {
            $this->refuseIfTheSponsorBringsAnother($game);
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

    /**
     * Un joueur n'amène qu'un jeu (décision de l'organisateur du 30 septembre
     * 2026). La garde vit ici, comme celle de la fenêtre, pour tenir quel que
     * soit l'écran : l'ajout au desk, la remise d'un jeu retiré, la commande de
     * secours.
     *
     * C'est le **proposeur** qu'on regarde : `Game::approve()` le recopie en
     * parrain, et un jeu qui entre n'a pas encore de parrain.
     */
    private function refuseIfTheSponsorBringsAnother(Game $game): void
    {
        $sponsor = $game->getProposedBy();

        if (!$sponsor instanceof Participant) {
            return;
        }

        $other = $this->games->broughtBy($game->getEvent(), $sponsor, $game);

        if ($other instanceof Game) {
            throw GameRefused::sponsorAlreadyBrings($sponsor->getNickname(), $other->getName());
        }
    }
}
