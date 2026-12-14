<?php

declare(strict_types=1);

namespace App\Module\Duels\Service;

use App\Module\Core\Domain\Launch;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Domain\PhaseStatus;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Duels\Domain\DuelSide;
use App\Module\Duels\Domain\Exception\InvalidRound;
use App\Module\Duels\Domain\PairedDuel;
use App\Module\Duels\Domain\RoundPreview;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Event\DuelAnnounced;
use App\Module\Duels\Event\RoundPublished;
use App\Module\Duels\Repository\RoundRepository;
use App\Module\Games\Contract\CatalogueReaderInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Publier l'aperçu : le tour, son jeu et ses duels entrent en base, et la salle
 * l'apprend (doc/03-flow-partie.md §4).
 *
 * Le jeu du tour est copié sur chaque duel, et le rang de passage de
 * l'appariement devient la position du duel (#99). Un jeu ne porte qu'un tour
 * (#133) : c'est `UnplayedGames` qui dit si l'aperçu tombe encore juste.
 *
 * C'est ici, et nulle part ailleurs, qu'un duel naît. Chacun part `announced`
 * et emporte son `DuelAnnounced` : Betting l'écoute et ouvre le marché, avec
 * l'amorce de la maison. Le duel joker aussi, depuis #135 : il a deux camps,
 * donc une cote de chaque côté, et son annonce dit lequel tient le joker.
 *
 * Rien avant le lancement : un aperçu vit en session entre le geste qui le
 * compose et celui qui le publie, et rien n'empêchait jusqu'ici qu'il y soit
 * entré avant que la partie ne soit lancée (MVP-19b, #96).
 *
 * Tout est écrit dans une transaction : un tour à moitié publié laisserait des
 * joueurs sans duel et des marchés sans sujet.
 */
final readonly class PublishRound
{
    public const string GESTURE = 'de publier un tour';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private RoundRepository $rounds,
        private ParticipantRepository $participants,
        private UnplayedGames $unplayedGames,
        private MessageBusInterface $bus,
        private CatalogueReaderInterface $catalogue,
    ) {
    }

    public function __invoke(Event $event, RoundPreview $preview): Round
    {
        $obstacle = Launch::obstacle($event->getStatus(), self::GESTURE);

        if (null !== $obstacle) {
            throw new InvalidRound($obstacle);
        }

        if ($this->rounds->lastNumber($event) >= $preview->number) {
            throw new InvalidRound(\sprintf('Le tour %d est déjà publié. Régénère l\'aperçu.', $preview->number));
        }

        // L'aperçu a vécu en session entre les deux gestes : le jeu a pu quitter
        // le catalogue, ou un second onglet le prendre, depuis qu'on l'a choisi
        // (#99, #133).
        $this->unplayedGames->refuseUnlessPlayable($event, $preview->game->id->toRfc4122());

        $phase = $this->duelsPhase($event);
        $legsToWin = $event->getRules()->duels->legsToWin;
        $players = $this->playersById($event);
        $this->refuseAnyoneLeftOut($players, $preview);
        $gameId = $preview->game->id;

        $round = $this->entityManager->wrapInTransaction(
            function (EntityManagerInterface $entityManager) use ($event, $phase, $preview, $gameId, $legsToWin, $players): Round {
                $round = Round::published($event, $phase, $preview->number, $gameId);
                $entityManager->persist($round);

                foreach ($preview->pairing->duels as $paired) {
                    // Un duel joker se pose comme un autre : deux joueurs, le jeu
                    // du tour, son rang dans la file. Seule la marque le
                    // distingue, et l'appariement dit qui la porte (#135).
                    if (null === $paired->b) {
                        throw new InvalidRound('L\'appariement n\'a nommé personne pour tenir le joker. Régénère le tour.');
                    }

                    $entityManager->persist(Duel::announce(
                        $round,
                        $this->playerOf($players, $paired->a),
                        $this->playerOf($players, $paired->b),
                        $gameId,
                        $paired->position,
                        $legsToWin,
                        $paired->relaxationValues(),
                        $this->jokerSideOf($paired),
                    ));
                }

                $entityManager->flush();

                return $round;
            },
        );

        $this->bus->dispatch(new RoundPublished($round->getId(), $event->getId(), $round->getNumber()));

        // Relu au catalogue, et non dans l'aperçu : le réglage a pu changer
        // entre l'aperçu et la publication (#276).
        $opensBets = $this->catalogue->find($event, $gameId)->opensBets ?? true;

        foreach ($round->getDuels() as $duel) {
            $opponent = $duel->getParticipantB();

            if (!$opponent instanceof Participant) {
                continue;
            }

            $this->bus->dispatch(new DuelAnnounced(
                $duel->getId(),
                $event->getId(),
                $duel->getParticipantA()->getId(),
                $duel->getParticipantA()->getNickname(),
                $opponent->getId(),
                $opponent->getNickname(),
                $duel->getJoker()?->getId(),
                $opensBets,
            ));
        }

        return $round;
    }

    /** Le camp que l'appariement a nommé pour tenir le joker, s'il en a nommé un. */
    private function jokerSideOf(PairedDuel $paired): ?DuelSide
    {
        if (null === $paired->joker) {
            return null;
        }

        return $paired->joker === $paired->a ? DuelSide::A : DuelSide::B;
    }

    /**
     * La phase qui porte les duels.
     *
     * Une phase **close** arrête la publication : ses duels non joués viennent
     * d'être annulés par la clôture, et rien ne repasserait annuler ceux qu'on
     * poserait après — ils resteraient annoncés, marchés ouverts et amorce de
     * la maison débitée, jusqu'à la fin du week-end.
     *
     * Une phase seulement `pending`, en revanche, laisse publier : on ne
     * refuse que ce qui est certainement faux, et non un commissaire qui a
     * simplement pris de l'avance sur son programme. Le préalable a changé
     * depuis #96 : la partie, elle, doit être lancée, et c'est une garde en
     * amont qui le vérifie — donc « pris de l'avance » veut désormais dire
     * « sur une partie en cours », et non « sur une partie qui dort ».
     */
    private function duelsPhase(Event $event): Phase
    {
        foreach ($event->getPhases() as $phase) {
            if (PhaseKind::Duels !== $phase->getKind()) {
                continue;
            }

            if (PhaseStatus::Closed === $phase->getStatus()) {
                throw new InvalidRound(self::closedPhase($phase));
            }

            return $phase;
        }

        throw new InvalidRound('Le programme de cette partie ne compte aucune phase de duels.');
    }

    /**
     * La phrase qui refuse un tour sur une phase de duels close. `GenerateRound`
     * l'oppose aussi, pour que le desk ne compose pas un aperçu que la
     * publication rejetterait (#149).
     */
    public static function closedPhase(Phase $phase): string
    {
        return \sprintf('La phase « %s » est close : on n\'y publie plus de tour.', $phase->getLabel());
    }

    /**
     * @return array<string, Participant>
     */
    private function playersById(Event $event): array
    {
        $players = [];

        foreach ($this->participants->players($event) as $player) {
            $players[$player->getId()->toRfc4122()] = $player;
        }

        return $players;
    }

    /**
     * L'inverse : un joueur entré depuis l'aperçu — un retardataire que le
     * greffier vient de faire jouer (#264) — arrête la publication. Sans ce
     * refus, il sauterait ce tour sans que personne au desk ne le voie, alors
     * que l'écran de validation lui promettait le prochain.
     *
     * @param array<string, Participant> $players
     */
    private function refuseAnyoneLeftOut(array $players, RoundPreview $preview): void
    {
        $paired = [];

        foreach ($preview->pairing->duels as $duel) {
            $paired[$duel->a] = true;

            if (null !== $duel->b) {
                $paired[$duel->b] = true;
            }
        }

        foreach ($players as $id => $player) {
            if (!isset($paired[$id])) {
                throw new InvalidRound(\sprintf('%s a rejoint la partie depuis l\'aperçu. Régénère le tour.', $player->getNickname()));
            }
        }
    }

    /**
     * Un joueur de l'aperçu qui n'est plus au départ — forfait, exclusion —
     * arrête la publication : mieux vaut régénérer que publier un tour dont
     * un duel ne se jouera pas.
     *
     * @param array<string, Participant> $players
     */
    private function playerOf(array $players, string $participantId): Participant
    {
        if (!isset($players[$participantId])) {
            throw new InvalidRound('Un joueur de l\'aperçu n\'est plus au départ. Régénère le tour.');
        }

        return $players[$participantId];
    }
}
