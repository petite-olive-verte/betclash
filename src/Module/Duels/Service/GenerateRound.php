<?php

declare(strict_types=1);

namespace App\Module\Duels\Service;

use App\Module\Core\Domain\Launch;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Duels\Domain\Exception\InvalidRound;
use App\Module\Duels\Domain\IndividualRanking;
use App\Module\Duels\Domain\PairingInput;
use App\Module\Duels\Domain\RankingRow;
use App\Module\Duels\Domain\RoundPreview;
use App\Module\Duels\Domain\Standing;
use App\Module\Duels\Domain\SwissPairing;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Repository\DuelRepository;
use App\Module\Duels\Repository\RoundRepository;

/**
 * Composer le prochain tour sur le jeu que le desk a choisi, sans rien écrire
 * (doc/03-flow-partie.md §4).
 *
 * Un tour = un jeu (#99) : le commissaire le choisit parmi ceux qu'on n'a pas
 * encore joués, et tous les duels du tour s'y enchaînent. Le service rassemble
 * ce que l'appariement demande — le classement provisoire, l'historique du
 * week-end — puis appelle le domaine pur et rend un aperçu. C'est le
 * commissaire qui décide ensuite : publier, ou régénérer.
 *
 * Rien avant le lancement : tant que la partie n'est pas `running`, il n'y a
 * pas de tour à composer (MVP-19b, #96, doc/03-flow-partie.md §1). La garde
 * passe en premier, parce qu'une partie non lancée rend sans objet tout ce qui
 * vient après — le catalogue, l'effectif, le classement.
 *
 * Le seed est le **numéro du tour**. Deux générations du même tour rendent
 * donc le même appariement tant que rien n'a bougé : le commissaire qui
 * recharge sa page ne voit pas les duels changer sous ses yeux.
 */
final readonly class GenerateRound
{
    public const string GESTURE = 'de générer un tour';

    public function __construct(
        private RoundRepository $rounds,
        private DuelRepository $duels,
        private ParticipantRepository $participants,
        private UnplayedGames $unplayedGames,
    ) {
    }

    public function __invoke(Event $event, string $gameId): RoundPreview
    {
        $obstacle = Launch::obstacle($event->getStatus(), self::GESTURE);

        if (null !== $obstacle) {
            throw new InvalidRound($obstacle);
        }

        $number = $this->rounds->lastNumber($event) + 1;
        $game = $this->unplayedGames->refuseUnlessPlayable($event, $gameId);

        $players = $this->participants->players($event);

        if (\count($players) < 2) {
            throw new InvalidRound(\sprintf('Il faut au moins deux joueurs pour apparier un tour, et il y en a %d.', \count($players)));
        }

        $history = $this->duels->history($event);

        $pairing = SwissPairing::pair(new PairingInput(
            standings: $this->standings($event, $players),
            pastOpponents: $this->pastOpponents($history),
            pastByes: $this->pastByes($history),
            seed: $number,
        ));

        return new RoundPreview($number, $game, $pairing, $this->nicknames($players));
    }

    /**
     * Le classement provisoire, celui-là même que l'écran maître affiche
     * (doc/08-appariement-suisse.md §6).
     *
     * Il passe par `IndividualRanking`, comme le cache du MVP-15 : une seule
     * règle de départage pour apparier et pour montrer. Deux implémentations
     * finiraient par diverger, et l'écart se verrait le jour J — un tour
     * apparié sur un classement que personne ne lit.
     *
     * @param list<Participant> $players
     *
     * @return list<Standing>
     */
    private function standings(Event $event, array $players): array
    {
        $ranking = IndividualRanking::of(
            \array_map(static fn (Participant $player): string => $player->getId()->toRfc4122(), $players),
            $this->duels->outcomes($event),
        );

        return \array_map(
            static fn (RankingRow $row): Standing => new Standing($row->participantId, $row->points, $row->buchholz, $row->legsDiff()),
            $ranking,
        );
    }

    /**
     * @param list<Duel> $history
     *
     * @return array<string, list<string>>
     */
    private function pastOpponents(array $history): array
    {
        $opponents = [];

        foreach ($history as $duel) {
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
     * @param list<Duel> $history
     *
     * @return list<string>
     */
    private function pastByes(array $history): array
    {
        $byes = [];

        foreach ($history as $duel) {
            if ($duel->isBye()) {
                $byes[] = $duel->getParticipantA()->getId()->toRfc4122();
            }
        }

        return $byes;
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
