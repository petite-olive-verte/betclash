<?php

declare(strict_types=1);

namespace App\Module\Duels\Realtime;

use App\Module\Betting\Contract\MarketLocatorInterface;
use App\Module\Core\Entity\Participant;
use App\Module\Duels\Contract\PlayerDuelReaderInterface;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Event\LegRecorded;
use App\Module\Duels\Event\PlayerCheckedIn;
use App\Module\Duels\Event\RoundPublished;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Shared\Realtime\Publish;
use App\Shared\Realtime\Topic;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * « Ton duel » arrive tout seul sur le téléphone (MVP-16,
 * doc/07-temps-reel.md §3).
 *
 * Deux moments le déclenchent : le **tour publié**, qui donne son adversaire et
 * son rang de passage à chaque joueur, et la **manche saisie**, qui fait bouger
 * le score puis rend le verdict.
 *
 * La carte part sur le **canal privé** de chaque joueur, jamais sur celui du
 * duel : elle est tournée du côté de celui qui la lit — « toi 1, Alice 0 » sur
 * un téléphone, l'inverse sur l'autre. Un fragment public ne saurait pas de
 * quel côté se mettre.
 *
 * Ce qui est poussé n'est pas le duel qui vient de bouger : c'est le duel qui
 * mérite l'écran de ce joueur à cet instant. Un verdict du tour 3 ne chasse
 * donc pas le duel du tour 4 déjà annoncé.
 */
final readonly class PlayerDuelPublisher
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private PlayerDuelReaderInterface $reader,
        private Publish $publish,
        private MarketLocatorInterface $markets,
        private CatalogueReaderInterface $catalogue,
    ) {
    }

    #[AsMessageHandler]
    public function onRoundPublished(RoundPublished $published): void
    {
        $round = $this->entityManager->find(Round::class, $published->roundId);

        if (!$round instanceof Round) {
            return;
        }

        foreach ($round->getDuels() as $duel) {
            $this->push($duel);
        }
    }

    #[AsMessageHandler]
    public function onLegRecorded(LegRecorded $recorded): void
    {
        $duel = $this->entityManager->find(Duel::class, $recorded->duelId);

        if ($duel instanceof Duel) {
            $this->push($duel);
        }
    }

    /**
     * « Je suis là » (#185) : les deux téléphones du duel l'apprennent — le
     * sien confirme, celui d'en face lit que l'adversaire attend — et la
     * ligne du duel repart au desk, sur le canal du duel.
     */
    #[AsMessageHandler]
    public function onPlayerCheckedIn(PlayerCheckedIn $checkedIn): void
    {
        $duel = $this->entityManager->find(Duel::class, $checkedIn->duelId);

        if (!$duel instanceof Duel) {
            return;
        }

        $this->push($duel);

        $this->publish->stream(
            Topic::duel($duel->getEvent()->getId(), $duel->getId()),
            'realtime/_desk-scoring-row.html.twig',
            ['duel' => $duel, 'games' => $this->gameNames($duel)],
        );
    }

    /** Au seul joueur du joker, qui n'a pas d'adversaire — aux deux sinon. */
    private function push(Duel $duel): void
    {
        foreach ([$duel->getParticipantA(), $duel->getParticipantB()] as $player) {
            if ($player instanceof Participant) {
                $focus = $this->reader->duelOf($player);

                $this->publish->stream(
                    Topic::participant($duel->getEvent()->getId(), $player->getId()),
                    'realtime/_player-duel.html.twig',
                    [
                        'duel' => $focus,
                        // Les parts de la salle sur son duel (#184) : la carte
                        // repoussée les emporte, sinon elle les effacerait.
                        'duelMarket' => null === $focus?->duelId
                            ? null
                            : $this->markets->snapshotsOfDuels($duel->getEvent(), [$focus->duelId])[$focus->duelId] ?? null,
                    ],
                );
            }
        }
    }

    /**
     * Les noms des jeux, comme la liste du desk les lit.
     *
     * @return array<string, string>
     */
    private function gameNames(Duel $duel): array
    {
        $names = [];

        foreach ($this->catalogue->forDuels($duel->getEvent()) as $game) {
            $names[$game->id->toRfc4122()] = $game->name;
        }

        return $names;
    }
}
