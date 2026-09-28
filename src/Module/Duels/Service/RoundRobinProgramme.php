<?php

declare(strict_types=1);

namespace App\Module\Duels\Service;

use App\Module\Core\Entity\Event;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Duels\Domain\Exception\InvalidRound;
use App\Module\Duels\Domain\PlayerRoundRobin;
use App\Module\Duels\Domain\RoundRobinStep;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Repository\RoundRepository;
use App\Module\Games\Contract\CatalogueEntry;
use App\Module\Games\Contract\CatalogueReaderInterface;

/**
 * Le jeu du prochain tour, et où il en est (MVP-13c, #123).
 *
 * Deux régimes, et c'est tout le ticket : ou bien un round-robin est en cours et
 * le prochain tour s'y joue — le desk n'a rien à choisir —, ou bien il est
 * terminé et le desk choisit un jeu parmi ceux qu'aucun tour ne porte
 * (`UnplayedGames`). On ne passe au jeu suivant qu'une fois le round-robin
 * courant **publié** jusqu'au bout : publié, et non joué, pour qu'un duel resté
 * annoncé — joueur sorti de la salle, joker — ne bloque jamais le catalogue.
 *
 * Le chevauchement qu'ADR-018 autorise sans garde ni avertissement reste
 * autorisé : le commissaire peut publier le tour k+1 pendant que le k se joue.
 * Ce qui est refusé, c'est d'**entrelacer deux jeux**.
 *
 * Rien ne se garde en base : le rang du prochain tour est le nombre de tours
 * déjà publiés sur ce jeu, et la cible se recompte sur l'effectif **du moment**.
 * Un forfait peut donc terminer un jeu par le bas, un retardataire le rouvrir —
 * conséquences assumées, écrites dans doc/08-appariement-suisse.md.
 *
 * Trois appelants — générer, publier, et l'écran du desk — donc un service,
 * plutôt qu'un calcul recopié dans chacun.
 */
final readonly class RoundRobinProgramme
{
    public function __construct(
        private RoundRepository $rounds,
        private ParticipantRepository $participants,
        private UnplayedGames $unplayedGames,
        private CatalogueReaderInterface $catalogue,
    ) {
    }

    /**
     * Le round-robin en cours, s'il lui reste un tour à publier.
     *
     * C'est le jeu du **dernier** tour posé qui le porte : les jeux ne
     * s'entrelacent pas, donc le dernier tour dit à quoi la salle joue.
     */
    public function inProgress(Event $event): ?RoundRobinStep
    {
        $rounds = $this->rounds->of($event);
        $last = \end($rounds);

        if (!$last instanceof Round) {
            return null;
        }

        $gameId = $last->getGameId();
        $played = \count(\array_filter(
            $rounds,
            static fn (Round $round): bool => $round->getGameId()->equals($gameId),
        ));

        $total = $this->total($event);

        if ($played >= $total) {
            return null;
        }

        $game = $this->entry($event, $gameId->toRfc4122());

        // Le jeu a quitté le catalogue : son round-robin s'arrête là, et le desk
        // en choisit un autre. Rien ne rend le jeu, comme pour tout tour publié
        // (ADR-018).
        return $game instanceof CatalogueEntry ? new RoundRobinStep($game, $played, $total) : null;
    }

    /**
     * Le tour que le desk s'apprête à composer : la continuation du round-robin
     * courant, ou le premier tour du jeu qu'il choisit.
     *
     * `$gameId` nul veut dire « celui que le programme désigne » : la
     * continuation, sinon le premier jeu qui reste à jouer — celui que le
     * formulaire propose par défaut.
     */
    public function stepFor(Event $event, ?string $gameId): RoundRobinStep
    {
        $inProgress = $this->inProgress($event);

        if ($inProgress instanceof RoundRobinStep) {
            if (null !== $gameId && $gameId !== $inProgress->game->id->toRfc4122()) {
                throw new InvalidRound(\sprintf('Le round-robin de « %s » n\'est pas terminé : il y reste %d tour%s à publier avant de changer de jeu.', $inProgress->game->name, $inProgress->left(), $inProgress->left() > 1 ? 's' : ''));
            }

            return $inProgress;
        }

        return new RoundRobinStep($this->unplayedGames->refuseUnlessPlayable($event, $gameId), 0, $this->total($event));
    }

    /**
     * Ce qui empêche de générer un tour, s'il y a quelque chose : un round-robin
     * en cours n'a aucun obstacle — son tour suivant attend —, et sinon c'est le
     * catalogue qui parle.
     */
    public function obstacle(Event $event): ?string
    {
        if ($this->inProgress($event) instanceof RoundRobinStep) {
            return null;
        }

        return $this->unplayedGames->obstacle($event);
    }

    /** Combien de tours le round-robin d'un jeu compte, au vu de l'effectif du moment. */
    private function total(Event $event): int
    {
        return PlayerRoundRobin::rounds(\count($this->participants->players($event)));
    }

    private function entry(Event $event, string $gameId): ?CatalogueEntry
    {
        foreach ($this->catalogue->forDuels($event) as $game) {
            if ($game->id->toRfc4122() === $gameId) {
                return $game;
            }
        }

        return null;
    }
}
