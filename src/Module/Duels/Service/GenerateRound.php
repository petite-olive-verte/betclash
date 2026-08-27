<?php

declare(strict_types=1);

namespace App\Module\Duels\Service;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Duels\Domain\Exception\InvalidRound;
use App\Module\Duels\Domain\PairingInput;
use App\Module\Duels\Domain\RoundPreview;
use App\Module\Duels\Domain\Standing;
use App\Module\Duels\Domain\SwissPairing;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Repository\DuelRepository;
use App\Module\Duels\Repository\RoundRepository;
use App\Module\Games\Contract\CatalogueEntry;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Shared\Config\BetclashConfig;

/**
 * Composer le prochain tour, sans rien écrire (doc/03-flow-partie.md §4).
 *
 * Le service rassemble ce que l'appariement demande — le classement
 * provisoire, l'historique du week-end, la capacité du catalogue — puis
 * appelle le domaine pur et rend un aperçu. C'est le commissaire qui décide
 * ensuite : publier, ou régénérer.
 *
 * Le seed est le **numéro du tour**. Deux générations du même tour rendent
 * donc le même appariement tant que rien n'a bougé : le commissaire qui
 * recharge sa page ne voit pas les duels changer sous ses yeux.
 */
final readonly class GenerateRound
{
    public function __construct(
        private RoundRepository $rounds,
        private DuelRepository $duels,
        private ParticipantRepository $participants,
        private CatalogueReaderInterface $catalogue,
        private BetclashConfig $config,
    ) {
    }

    public function __invoke(Event $event): RoundPreview
    {
        $number = $this->rounds->lastNumber($event) + 1;

        if ($number > $this->config->duels->rounds) {
            throw new InvalidRound(\sprintf('L\'édition compte %d tours, et ils sont tous publiés.', $this->config->duels->rounds));
        }

        $players = $this->participants->players($event);

        if (\count($players) < 2) {
            throw new InvalidRound(\sprintf('Il faut au moins deux joueurs pour apparier un tour, et il y en a %d.', \count($players)));
        }

        $catalogue = $this->catalogue->forDuels($event);

        if ([] === $catalogue) {
            throw new InvalidRound('Aucun jeu de duel n\'est retenu au catalogue : il n\'y a nulle part où jouer.');
        }

        $history = $this->duels->history($event);

        $pairing = SwissPairing::pair(new PairingInput(
            standings: $this->standings($players, $history),
            gameCapacity: $this->capacity($catalogue),
            pastOpponents: $this->pastOpponents($history),
            pastGames: $this->pastGames($history),
            pastByes: $this->pastByes($history),
            seed: $number,
        ));

        return new RoundPreview($number, $pairing, $this->nicknames($players), $this->gameNames($catalogue));
    }

    /**
     * Le classement provisoire, lu des seuls duels réglés
     * (doc/08-appariement-suisse.md §6). Le classement du MVP-15 s'appuiera
     * sur les mêmes faits : ici on ne fait que les additionner à la volée,
     * parce qu'il n'y a rien de plus à en tirer avant l'appariement.
     *
     * @param list<Participant> $players
     * @param list<Duel>        $history
     *
     * @return list<Standing>
     */
    private function standings(array $players, array $history): array
    {
        $points = [];
        $legsDiff = [];

        foreach ($history as $duel) {
            if (null === $duel->getSettledAt() || !$duel->getParticipantB() instanceof Participant) {
                continue;
            }

            $a = $duel->getParticipantA()->getId()->toRfc4122();
            $b = $duel->getParticipantB()->getId()->toRfc4122();

            $points[$a] = ($points[$a] ?? 0) + $duel->getPointsA();
            $points[$b] = ($points[$b] ?? 0) + $duel->getPointsB();
            $legsDiff[$a] = ($legsDiff[$a] ?? 0) + $duel->getScoreA() - $duel->getScoreB();
            $legsDiff[$b] = ($legsDiff[$b] ?? 0) + $duel->getScoreB() - $duel->getScoreA();
        }

        $opponents = $this->pastOpponents($history);

        return \array_map(
            static function (Participant $player) use ($points, $legsDiff, $opponents): Standing {
                $id = $player->getId()->toRfc4122();
                // Buchholz : la somme des points de ceux qu'on a déjà croisés.
                // Un adversaire fort vaut un départage favorable.
                $buchholz = \array_sum(\array_map(
                    static fn (string $opponent): int => $points[$opponent] ?? 0,
                    $opponents[$id] ?? [],
                ));

                return new Standing($id, $points[$id] ?? 0, $buchholz, $legsDiff[$id] ?? 0);
            },
            $players,
        );
    }

    /**
     * @param list<CatalogueEntry> $catalogue
     *
     * @return array<string, int>
     */
    private function capacity(array $catalogue): array
    {
        $capacity = [];

        foreach ($catalogue as $game) {
            $capacity[$game->id->toRfc4122()] = $game->tables;
        }

        return $capacity;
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
     * @return array<string, list<string>>
     */
    private function pastGames(array $history): array
    {
        $games = [];

        foreach ($history as $duel) {
            $gameId = $duel->getGameId();
            $b = $duel->getParticipantB();

            // Un bye n'occupe aucun terrain : il ne consomme pas de jeu.
            if (null === $gameId || !$b instanceof Participant) {
                continue;
            }

            $games[$duel->getParticipantA()->getId()->toRfc4122()][] = $gameId->toRfc4122();
            $games[$b->getId()->toRfc4122()][] = $gameId->toRfc4122();
        }

        return $games;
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

    /**
     * @param list<CatalogueEntry> $catalogue
     *
     * @return array<string, string>
     */
    private function gameNames(array $catalogue): array
    {
        $names = [];

        foreach ($catalogue as $game) {
            $names[$game->id->toRfc4122()] = $game->name;
        }

        return $names;
    }
}
