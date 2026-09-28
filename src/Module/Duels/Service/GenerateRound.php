<?php

declare(strict_types=1);

namespace App\Module\Duels\Service;

use App\Module\Core\Domain\Launch;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Duels\Domain\Exception\InvalidRound;
use App\Module\Duels\Domain\PlayerRoundRobin;
use App\Module\Duels\Domain\RoundPreview;
use App\Module\Duels\Repository\DuelRepository;
use App\Module\Duels\Repository\RoundRepository;
use Symfony\Component\Uid\Uuid;

/**
 * Composer le prochain tour du round-robin en cours, sans rien écrire
 * (doc/03-flow-partie.md §4).
 *
 * Un jeu donne **plusieurs** tours (MVP-13c, #123) : autant qu'il en faut pour
 * que chaque joueur affronte tous les autres dessus. Le desk choisit le jeu au
 * premier tour du round-robin ; les suivants s'y jouent sans qu'il ait à le
 * redire, et c'est `RoundRobinProgramme` qui tranche lequel des deux régimes
 * s'applique. Le service rassemble ce que l'appariement demande — l'effectif du
 * moment, les paires déjà rencontrées sur ce jeu — puis appelle le domaine pur
 * et rend un aperçu. C'est le commissaire qui décide ensuite : publier, ou
 * régénérer.
 *
 * Rien avant le lancement : tant que la partie n'est pas `running`, il n'y a
 * pas de tour à composer (MVP-19b, #96, doc/03-flow-partie.md §1). La garde
 * passe en premier, parce qu'une partie non lancée rend sans objet tout ce qui
 * vient après — le catalogue, l'effectif, le round-robin.
 *
 * Il n'y a plus de seed : le cercle se déroule dans l'ordre d'arrivée des
 * joueurs, donc deux générations du même tour rendent le même appariement tant
 * que l'effectif n'a pas bougé. Le commissaire qui recharge sa page ne voit pas
 * les duels changer sous ses yeux.
 */
final readonly class GenerateRound
{
    public const string GESTURE = 'de générer un tour';

    public function __construct(
        private RoundRepository $rounds,
        private DuelRepository $duels,
        private ParticipantRepository $participants,
        private RoundRobinProgramme $programme,
    ) {
    }

    public function __invoke(Event $event, ?string $gameId = null): RoundPreview
    {
        $obstacle = Launch::obstacle($event->getStatus(), self::GESTURE);

        if (null !== $obstacle) {
            throw new InvalidRound($obstacle);
        }

        $number = $this->rounds->lastNumber($event) + 1;
        $step = $this->programme->stepFor($event, $gameId);

        $players = $this->participants->players($event);

        if (\count($players) < 2) {
            throw new InvalidRound(\sprintf('Il faut au moins deux joueurs pour apparier un tour, et il y en a %d.', \count($players)));
        }

        $pairing = PlayerRoundRobin::round(
            \array_map(static fn (Participant $player): string => $player->getId()->toRfc4122(), $players),
            $step->index,
            $this->pastOpponentsOn($event, $step->game->id),
        );

        return new RoundPreview($number, $step->game, $pairing, $step->number(), $step->total, $this->nicknames($players));
    }

    /**
     * Qui s'est déjà rencontré **sur ce jeu**. À effectif constant, le cercle n'y
     * ramène personne ; c'est après un forfait ou l'arrivée d'un retardataire
     * qu'une paire peut revenir, et l'appariement la déclare alors plutôt que de
     * la taire (doc/08-appariement-suisse.md §4).
     *
     * Les autres jeux ne comptent pas : tout le monde se rencontre de nouveau au
     * jeu suivant, c'est le modèle.
     *
     * @return array<string, list<string>>
     */
    private function pastOpponentsOn(Event $event, Uuid $gameId): array
    {
        $opponents = [];

        foreach ($this->duels->history($event) as $duel) {
            $b = $duel->getParticipantB();

            if (!$b instanceof Participant || !$duel->getRound()->getGameId()->equals($gameId)) {
                continue;
            }

            $left = $duel->getParticipantA()->getId()->toRfc4122();
            $right = $b->getId()->toRfc4122();

            $opponents[$left][] = $right;
            $opponents[$right][] = $left;
        }

        return $opponents;
    }

    /**
     * @param list<Participant> $players
     *
     * @return array<string, string>
     */
    private function nicknames(array $players): array
    {
        $nicknames = [];

        foreach ($players as $player) {
            $nicknames[$player->getId()->toRfc4122()] = $player->getNickname();
        }

        return $nicknames;
    }
}
