<?php

declare(strict_types=1);

namespace App\Module\Duels\Service;

use App\Module\Core\Domain\Launch;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Domain\PhaseStatus;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Duels\Domain\Exception\InvalidRound;
use App\Module\Duels\Domain\JokerDraw;
use App\Module\Duels\Domain\PlayerRoundRobin;
use App\Module\Duels\Domain\RoundPreview;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Repository\DuelRepository;
use App\Module\Duels\Repository\RoundRepository;

/**
 * Composer le prochain tour, sans rien écrire (doc/03-flow-partie.md §4).
 *
 * Un jeu donne **un seul tour** (MVP-13d, #133) : le desk le choisit parmi ceux
 * qu'aucun tour ne porte encore, et c'est `UnplayedGames` qui dit lesquels.
 * L'adversaire, lui, tourne d'un jeu au suivant — la méthode du cercle avance
 * d'un cran à chaque tour publié de la partie, et non plus à chaque tour d'un
 * même jeu.
 *
 * Le service rassemble ce que l'appariement demande — l'effectif du moment, les
 * paires déjà rencontrées, les jokers déjà tenus — puis appelle le domaine pur
 * et rend un aperçu. C'est le commissaire qui décide ensuite : publier, ou
 * régénérer.
 *
 * Rien avant le lancement : tant que la partie n'est pas `running`, il n'y a
 * pas de tour à composer (MVP-19b, #96, doc/03-flow-partie.md §1). La garde
 * passe en premier, parce qu'une partie non lancée rend sans objet tout ce qui
 * vient après — le catalogue, l'effectif, la rotation.
 *
 * L'appariement n'a pas de seed : le cercle se déroule dans l'ordre d'arrivée
 * des joueurs, donc deux générations du même tour rendent les mêmes paires tant
 * que l'effectif n'a pas bougé. Seul le **nom du joker** peut changer d'une
 * génération à l'autre, quand les trois premiers critères ne départagent pas et
 * que le tirage tranche (#135). Le commissaire qui recharge sa page ne voit rien
 * bouger pour autant : l'aperçu vit en session, et c'est régénérer qui retire.
 */
final readonly class GenerateRound
{
    public const string GESTURE = 'de générer un tour';

    public function __construct(
        private RoundRepository $rounds,
        private DuelRepository $duels,
        private ParticipantRepository $participants,
        private UnplayedGames $unplayedGames,
        private JokerDraw $jokerDraw,
    ) {
    }

    public function __invoke(Event $event, ?string $gameId = null): RoundPreview
    {
        $obstacle = Launch::obstacle($event->getStatus(), self::GESTURE) ?? self::closedDuelsPhase($event);

        if (null !== $obstacle) {
            throw new InvalidRound($obstacle);
        }

        $number = $this->rounds->lastNumber($event) + 1;
        $game = $this->unplayedGames->refuseUnlessPlayable($event, $gameId);

        $players = $this->participants->players($event);

        if (\count($players) < 2) {
            throw new InvalidRound(\sprintf('Il faut au moins deux joueurs pour apparier un tour, et il y en a %d.', \count($players)));
        }

        $played = $this->duels->history($event);

        // Le cran de la rotation est le nombre de tours déjà publiés sur toute
        // la partie — les numéros se suivent à partir de 1, donc c'est le
        // numéro de ce tour-ci moins un. Le cercle boucle au-delà de sa
        // longueur, et ce qu'il répète, il le déclare (#133).
        $pairing = PlayerRoundRobin::round(
            \array_map(static fn (Participant $player): string => $player->getId()->toRfc4122(), $players),
            $number - 1,
            $this->pastOpponents($played),
            $this->pastJokers($played),
            $this->jokerDraw,
        );

        return new RoundPreview($number, $game, $pairing, $this->nicknames($players));
    }

    /**
     * La phase des duels close, s'il y en a une : le samedi est fini, et un
     * tour composé maintenant serait refusé à la publication (#149). Le desk
     * lit la même phrase pour ne pas offrir le formulaire.
     */
    public static function closedDuelsPhase(Event $event): ?string
    {
        foreach ($event->getPhases() as $phase) {
            if (PhaseKind::Duels === $phase->getKind() && PhaseStatus::Closed === $phase->getStatus()) {
                return PublishRound::closedPhase($phase);
            }
        }

        return null;
    }

    /**
     * Qui s'est déjà rencontré **dans la partie**, tous jeux confondus (#133).
     *
     * Le cercle ne ramène personne tant que le catalogue ne dépasse pas sa
     * longueur et que l'effectif ne bouge pas. Au-delà — bouclage, forfait,
     * retardataire — une paire peut revenir, et l'appariement la déclare alors
     * plutôt que de la taire (doc/08-appariement-suisse.md §4).
     *
     * @param list<Duel> $played
     *
     * @return array<string, list<string>>
     */
    private function pastOpponents(array $played): array
    {
        $opponents = [];

        foreach ($played as $duel) {
            $b = $duel->getParticipantB();

            if (!$b instanceof Participant) {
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
     * Qui a déjà **tenu** le joker, et combien de fois : un nom par duel tenu,
     * répétitions comprises. C'est le deuxième critère de nomination qui le lit,
     * pour que la charge tourne sur tout l'effectif (#135).
     *
     * Le sujet a changé avec #135 : il désignait le joueur seul, il désigne
     * maintenant celui qui lui fait face. La reprise se déclare sur ce même
     * sujet (`repeated_joker`).
     *
     * @param list<Duel> $played
     *
     * @return list<string>
     */
    private function pastJokers(array $played): array
    {
        $jokers = [];

        foreach ($played as $duel) {
            $joker = $duel->getJoker();

            if ($joker instanceof Participant) {
                $jokers[] = $joker->getId()->toRfc4122();
            }
        }

        return $jokers;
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
