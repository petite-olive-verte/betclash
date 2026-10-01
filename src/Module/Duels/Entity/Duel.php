<?php

declare(strict_types=1);

namespace App\Module\Duels\Entity;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Duels\Domain\DuelSide;
use App\Module\Duels\Domain\DuelStatus;
use App\Module\Duels\Domain\Exception\InvalidDuel;
use App\Module\Duels\Repository\DuelRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Deux joueurs, le jeu de leur tour, et leur rang dans la file
 * (doc/02-base-de-donnees.md §4).
 *
 * Le jeu est **copié** du tour à l'annonce (#99), comme `legs_to_win` l'est de
 * la configuration : les écrans et les marchés le lisent sur le duel, et il
 * reste juste quand on relit le tour plus tard. Il n'est désigné que par son
 * identifiant : `Games` est un autre module, et on ne traverse pas une
 * frontière par une clé étrangère (doc/01-architecture.md §3.4).
 *
 * `position` est l'ordre de passage sur le terrain du jeu, de 1 à n : les
 * duels d'un tour s'enchaînent, ils ne se jouent plus en même temps. Elle
 * n'est pas opposable — le greffier saisit dans l'ordre qu'il veut.
 *
 * Un **duel joker** est un duel comme un autre — deux joueurs, un marché, des
 * manches, un vainqueur — à ceci près qu'un de ses deux camps *tient le joker*
 * (#135) : l'application l'a nommé pour faire face au joueur que l'effectif
 * impair laissait seul, et il joue sans enjeu. `joker_side` dit lequel des deux,
 * et c'est de là que découle tout le reste : il ne marque aucun point, ne touche
 * aucun jeton, et n'entre pas au Buchholz de personne.
 *
 * `legs_to_win` est **copié** des règles de la partie à l'annonce. Son
 * *barème*, lui, se relit dans ces mêmes règles au règlement (`Verdict::of()`,
 * #171). Elles ne changent plus une fois la partie lancée (ADR-039).
 */
#[ORM\Entity(repositoryClass: DuelRepository::class)]
#[ORM\Table(name: 'duel_duel')]
#[ORM\Index(name: 'idx_duel_duel_round', columns: ['round_id'])]
#[ORM\Index(name: 'idx_duel_duel_event_status', columns: ['event_id', 'status'])]
class Duel
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Event::class)]
    #[ORM\JoinColumn(name: 'event_id', nullable: false, onDelete: 'CASCADE')]
    private Event $event;

    #[ORM\ManyToOne(targetEntity: Round::class, inversedBy: 'duels')]
    #[ORM\JoinColumn(name: 'round_id', nullable: false, onDelete: 'CASCADE')]
    private Round $round;

    #[ORM\ManyToOne(targetEntity: Participant::class)]
    #[ORM\JoinColumn(name: 'participant_a_id', nullable: false, onDelete: 'CASCADE')]
    private Participant $participantA;

    /**
     * Nul par héritage seul : les jokers d'avant #135 n'avaient pas
     * d'adversaire, et la migration les a annulés. Un duel neuf en a toujours
     * deux — `announce()` n'accepte plus qu'on l'annonce à un camp.
     */
    #[ORM\ManyToOne(targetEntity: Participant::class)]
    #[ORM\JoinColumn(name: 'participant_b_id', nullable: true, onDelete: 'CASCADE')]
    private ?Participant $participantB;

    /** Un jeu du catalogue, sans clé étrangère : c'est un autre module. */
    #[ORM\Column(name: 'game_id', type: UuidType::NAME, nullable: true)]
    private ?Uuid $gameId;

    /**
     * Le rang du duel dans la file du tour. Nullable par héritage : les exempts
     * d'avant #123 n'en ont pas, et tout duel posé depuis en porte une — joker
     * compris, puisqu'il passe comme les autres.
     */
    #[ORM\Column(name: 'position', type: Types::SMALLINT, nullable: true)]
    private ?int $position;

    #[ORM\Column(length: 16, enumType: DuelStatus::class)]
    private DuelStatus $status;

    /**
     * Le camp qui tient le joker, nul pour un duel ordinaire (#135). C'est
     * cette marque, et elle seule, qui décide de qui marque des points.
     */
    #[ORM\Column(name: 'joker_side', length: 1, nullable: true, enumType: DuelSide::class)]
    private ?DuelSide $jokerSide;

    #[ORM\Column(name: 'legs_to_win', type: Types::SMALLINT)]
    private int $legsToWin;

    /** @var Collection<int, Leg> */
    #[ORM\OneToMany(targetEntity: Leg::class, mappedBy: 'duel', cascade: ['persist'], orphanRemoval: true)]
    private Collection $legs;

    #[ORM\ManyToOne(targetEntity: Participant::class)]
    #[ORM\JoinColumn(name: 'winner_id', nullable: true, onDelete: 'SET NULL')]
    private ?Participant $winner = null;

    #[ORM\Column(name: 'score_a', type: Types::SMALLINT, options: ['default' => 0])]
    private int $scoreA = 0;

    #[ORM\Column(name: 'score_b', type: Types::SMALLINT, options: ['default' => 0])]
    private int $scoreB = 0;

    #[ORM\Column(name: 'points_a', type: Types::SMALLINT, options: ['default' => 0])]
    private int $pointsA = 0;

    #[ORM\Column(name: 'points_b', type: Types::SMALLINT, options: ['default' => 0])]
    private int $pointsB = 0;

    /**
     * Les contraintes que l'appariement a dû relâcher pour poser ce duel,
     * gardées telles que le commissaire les a lues avant de publier
     * (doc/08-appariement-suisse.md §4).
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $relaxations;

    /**
     * Quand chaque camp a dit « je suis là » (#185). Le greffier voit qui il
     * peut appeler ; le coup d'envoi rend l'information sans objet, mais elle
     * reste en base pour qui voudra relire la journée.
     */
    #[ORM\Column(name: 'ready_a_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $readyAAt = null;

    #[ORM\Column(name: 'ready_b_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $readyBAt = null;

    #[ORM\Column(name: 'started_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $startedAt = null;

    #[ORM\Column(name: 'settled_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $settledAt = null;

    #[ORM\Column(name: 'cancelled_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $cancelledAt = null;

    #[ORM\Column(name: 'cancel_reason', type: Types::TEXT, nullable: true)]
    private ?string $cancelReason = null;

    /**
     * Le commissaire a-t-il demandé que ce duel se rejoue ? C'est une
     * **intention**, pas une mécanique : rien ne recrée un duel, et le jeu du
     * tour reste consommé (#99). La paire, elle, redevient appariable, puisque
     * l'historique ignore les duels annulés. Le drapeau existe pour que les
     * écrans le disent aux joueurs.
     */
    #[ORM\Column(name: 'cancel_replay', options: ['default' => false])]
    private bool $cancelReplay = false;

    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER)]
    private int $version = 1;

    /**
     * @param list<string> $relaxations
     */
    private function __construct(
        Round $round,
        Participant $participantA,
        Participant $participantB,
        ?Uuid $gameId,
        ?int $position,
        DuelStatus $status,
        int $legsToWin,
        array $relaxations = [],
        ?DuelSide $jokerSide = null,
    ) {
        if ($participantA->getId()->equals($participantB->getId())) {
            throw new InvalidDuel('Un duel oppose deux joueurs, pas un joueur à lui-même.');
        }

        if ($legsToWin < 1) {
            throw new InvalidDuel(\sprintf('Un duel se gagne en au moins une manche, pas %d.', $legsToWin));
        }

        $this->id = Uuid::v7();
        $this->event = $round->getEvent();
        $this->round = $round;
        $this->participantA = $participantA;
        $this->participantB = $participantB;
        $this->gameId = $gameId;
        $this->position = $position;
        $this->status = $status;
        $this->jokerSide = $jokerSide;
        $this->legsToWin = $legsToWin;
        $this->relaxations = $relaxations;
        $this->legs = new ArrayCollection();
        $round->addDuel($this);
    }

    /**
     * Le duel tel que `PublishRound` le pose : annoncé, rang de passage
     * attribué, marché sur le point d'ouvrir.
     *
     * `$jokerSide` nomme le camp qui tient le joker, quand il y en a un : le
     * duel se joue, se saisit et se parie comme les autres, mais ce camp-là
     * n'a rien à gagner ni à perdre (#135).
     *
     * @param list<string> $relaxations
     */
    public static function announce(
        Round $round,
        Participant $participantA,
        Participant $participantB,
        Uuid $gameId,
        int $position,
        int $legsToWin,
        array $relaxations = [],
        ?DuelSide $jokerSide = null,
    ): self {
        return new self($round, $participantA, $participantB, $gameId, $position, DuelStatus::Announced, $legsToWin, $relaxations, $jokerSide);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getRound(): Round
    {
        return $this->round;
    }

    public function getParticipantA(): Participant
    {
        return $this->participantA;
    }

    public function getParticipantB(): ?Participant
    {
        return $this->participantB;
    }

    public function getGameId(): ?Uuid
    {
        return $this->gameId;
    }

    public function getPosition(): ?int
    {
        return $this->position;
    }

    public function getStatus(): DuelStatus
    {
        return $this->status;
    }

    public function getLegsToWin(): int
    {
        return $this->legsToWin;
    }

    /**
     * Les manches dans leur ordre de saisie.
     *
     * @return list<Leg>
     */
    public function getLegs(): array
    {
        $legs = $this->legs->toArray();

        \usort($legs, static fn (Leg $a, Leg $b): int => $a->getNumber() <=> $b->getNumber());

        return $legs;
    }

    /** @internal appelé par `Leg::__construct` */
    public function addLeg(Leg $leg): void
    {
        if (!$this->legs->contains($leg)) {
            $this->legs->add($leg);
        }
    }

    public function getWinner(): ?Participant
    {
        return $this->winner;
    }

    public function getScoreA(): int
    {
        return $this->scoreA;
    }

    public function getScoreB(): int
    {
        return $this->scoreB;
    }

    public function getPointsA(): int
    {
        return $this->pointsA;
    }

    public function getPointsB(): int
    {
        return $this->pointsB;
    }

    /**
     * @return list<string>
     */
    public function getRelaxations(): array
    {
        return $this->relaxations;
    }

    public function getStartedAt(): ?\DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getSettledAt(): ?\DateTimeImmutable
    {
        return $this->settledAt;
    }

    public function getCancelledAt(): ?\DateTimeImmutable
    {
        return $this->cancelledAt;
    }

    public function getCancelReason(): ?string
    {
        return $this->cancelReason;
    }

    public function isReplayed(): bool
    {
        return $this->cancelReplay;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getJokerSide(): ?DuelSide
    {
        return $this->jokerSide;
    }

    /** Un des deux camps tient-il le joker ? */
    public function isJoker(): bool
    {
        return null !== $this->jokerSide;
    }

    /** Le joueur qui tient le joker, quand ce duel en a un. */
    public function getJoker(): ?Participant
    {
        return match ($this->jokerSide) {
            DuelSide::A => $this->participantA,
            DuelSide::B => $this->participantB,
            null => null,
        };
    }

    public function holdsJoker(Participant $participant): bool
    {
        return $this->getJoker()?->getId()->equals($participant->getId()) ?? false;
    }

    /**
     * Ce que le barème accorderait à ce camp, le joker déduit (#135) : zéro
     * pour celui qui le tient, la valeur telle quelle pour l'autre.
     *
     * Publique parce que l'écran de confirmation du greffier annonce ce que la
     * saisie va écrire : il pose la même question au même objet, plutôt que de
     * recopier la règle et de finir par en promettre des points qui ne seront
     * jamais marqués.
     */
    public function pointsAwardedTo(DuelSide $side, int $points): int
    {
        return $side === $this->jokerSide ? 0 : $points;
    }

    /**
     * Un joueur du duel se signale à sa table (#185). Seulement sur un duel
     * annoncé : une fois lancé, le greffier n'a plus personne à chercher. Se
     * signaler deux fois ne change rien.
     */
    public function checkIn(Participant $player): void
    {
        if (DuelStatus::Announced !== $this->status) {
            throw new InvalidDuel('Le duel a déjà commencé : le commissaire sait que tu es là.');
        }

        if ($this->participantA->getId()->equals($player->getId())) {
            $this->readyAAt ??= new \DateTimeImmutable();

            return;
        }

        if ($this->participantB?->getId()->equals($player->getId()) ?? false) {
            $this->readyBAt ??= new \DateTimeImmutable();

            return;
        }

        throw new InvalidDuel('Ce n\'est pas ton duel.');
    }

    /** Ce joueur s'est-il signalé ? Faux pour qui n'est pas du duel. */
    public function isReady(Participant $player): bool
    {
        if ($this->participantA->getId()->equals($player->getId())) {
            return null !== $this->readyAAt;
        }

        if ($this->participantB?->getId()->equals($player->getId()) ?? false) {
            return null !== $this->readyBAt;
        }

        return false;
    }

    /**
     * Le coup d'envoi. C'est la première manche qui l'appelle en pratique —
     * le greffier n'a pas de bouton « démarrer » dans le MVP — et c'est lui
     * qui fait fermer le marché (doc/03-flow-partie.md §3.1).
     */
    public function start(): void
    {
        $this->startedAt = $this->transitionTo(DuelStatus::Running);
    }

    /**
     * Une manche de plus au compteur du joueur qui vient de la gagner.
     *
     * Le duel doit tourner : ni un duel qu'on n'a pas démarré, ni un duel
     * réglé n'accepte de saisie. Une manche de trop — au-delà de ce que le
     * format permet — est refusée aussi : le desk a raté un règlement.
     */
    public function recordLeg(Participant $winner, ?Participant $recordedBy = null): Leg
    {
        if (DuelStatus::Running !== $this->status) {
            throw new InvalidDuel(\sprintf('Un duel « %s » ne prend pas de manche.', $this->status->value));
        }

        if ($this->isDecided()) {
            throw new InvalidDuel('Ce duel est joué : il reste à confirmer le résultat, pas à saisir une manche.');
        }

        $leg = new Leg($this, \count($this->legs) + 1, $winner, $recordedBy);
        $this->tally();

        return $leg;
    }

    /**
     * Le geste de rattrapage du greffier : la dernière manche saisie n'a
     * jamais eu lieu (artboard « Desk · Saisie duel »).
     *
     * Il s'arrête au règlement. Défaire un duel réglé, ce serait reprendre des
     * jetons déjà payés : c'est une annulation, elle appartient au commissaire
     * (doc/03-flow-partie.md §3.1).
     */
    public function undoLastLeg(): Leg
    {
        if (DuelStatus::Running !== $this->status) {
            throw new InvalidDuel(\sprintf('Un duel « %s » n\'a pas de manche à reprendre.', $this->status->value));
        }

        $legs = $this->getLegs();
        $last = \end($legs);

        if (!$last instanceof Leg) {
            throw new InvalidDuel('Aucune manche n\'a encore été saisie sur ce duel.');
        }

        $this->legs->removeElement($last);
        $this->tally();

        return $last;
    }

    /** Un joueur a-t-il atteint le nombre de manches gagnantes du format ? */
    public function isDecided(): bool
    {
        return \max($this->scoreA, $this->scoreB) >= $this->legsToWin;
    }

    /**
     * Cette manche-là serait-elle la dernière ? C'est ce qui distingue un
     * appui de plus d'un verdict, donc ce qui déclenche l'écran de
     * confirmation (artboard « Desk · Confirmation »).
     */
    public function wouldDecide(Participant $winner): bool
    {
        $score = $winner->getId()->equals($this->participantA->getId()) ? $this->scoreA : $this->scoreB;

        return $score + 1 >= $this->legsToWin;
    }

    /** Celui qui mène, ou personne quand les deux sont à égalité. */
    public function getLeader(): ?Participant
    {
        if ($this->scoreA === $this->scoreB) {
            return null;
        }

        return $this->scoreA > $this->scoreB ? $this->participantA : $this->participantB;
    }

    /**
     * Le verdict. Les points viennent du barème de l'édition, calculé au
     * dehors : le duel les fige, il ne les invente pas
     * (doc/03-flow-partie.md §3.2).
     */
    public function settle(int $pointsA, int $pointsB): void
    {
        if (!$this->isDecided()) {
            throw new InvalidDuel(\sprintf('Ce duel en est à %d–%d : il se joue en %d manches gagnantes.', $this->scoreA, $this->scoreB, $this->legsToWin));
        }

        $this->settledAt = $this->transitionTo(DuelStatus::Settled);
        $this->winner = $this->getLeader();

        // Le camp qui tient le joker ne marque rien, quel que soit le barème et
        // quel que soit le résultat (#135). La remise à zéro est faite ici, et
        // non par l'appelant : « le joker ne compte pour rien » est un
        // invariant du duel, pas une consigne au greffier.
        $this->pointsA = $this->pointsAwardedTo(DuelSide::A, $pointsA);
        $this->pointsB = $this->pointsAwardedTo(DuelSide::B, $pointsB);
    }

    /**
     * Le commissaire arrête le duel : match arrangé, blessure, terrain
     * inondé (doc/03-flow-partie.md §3.1). Le motif est obligatoire et
     * public — il s'affiche à côté du duel, et c'est ce qui rend la décision
     * discutable plutôt qu'arbitraire.
     *
     * Un duel **réglé** n'est pas de ce ressort : reprendre des gains déjà
     * versés demande une écriture inverse au livre, et le MVP la réserve à
     * la commande console du commissaire (doc/13-tickets.md §1).
     */
    public function cancel(string $reason, bool $replay): void
    {
        $reason = \trim($reason);

        if ('' === $reason) {
            throw new InvalidDuel('Une annulation sans motif ne se justifie pas : dis pourquoi.');
        }

        if (DuelStatus::Settled === $this->status) {
            throw new InvalidDuel('Ce duel est réglé : son annulation reprend des gains déjà versés, et passe par la commande console `betclash:duel:cancel` (MVP-26).');
        }

        $this->markCancelled($reason, $replay);
    }

    /**
     * L'annulation **après** verdict : le match arrangé découvert au
     * dépouillement (MVP-26, doc/06-paris-et-cotes.md §7).
     *
     * Geste distinct de `cancel()`, et non un assouplissement de sa garde :
     * celle-ci tient le desk à l'écart d'une manœuvre qui reprend des jetons
     * déjà versés, et cette raison vaut toujours. Seule la commande console
     * passe par ici.
     *
     * Le vainqueur et les points **restent** posés. Le classement ne lit que
     * les duels réglés, ils y sont donc inertes ; et la reprise du gain de
     * terrain a besoin de savoir à qui il avait été versé, y compris quand on
     * relance la commande après un demi-échec.
     */
    public function cancelAfterSettlement(string $reason, bool $replay): void
    {
        $reason = \trim($reason);

        if ('' === $reason) {
            throw new InvalidDuel('Une annulation sans motif ne se justifie pas : dis pourquoi.');
        }

        if (DuelStatus::Settled !== $this->status) {
            throw new InvalidDuel(\sprintf('Ce duel est « %s » : il s\'annule comme les autres, sans reprise de gains.', $this->status->value));
        }

        $this->markCancelled($reason, $replay);
    }

    private function markCancelled(string $reason, bool $replay): void
    {
        $this->cancelledAt = $this->transitionTo(DuelStatus::Cancelled);
        $this->cancelReason = \mb_substr($reason, 0, 500);
        $this->cancelReplay = $replay;
    }

    /** Le score se relit des manches : il n'est jamais incrémenté à l'aveugle. */
    private function tally(): void
    {
        $this->scoreA = 0;
        $this->scoreB = 0;

        foreach ($this->legs as $leg) {
            if ($leg->getWinner()->getId()->equals($this->participantA->getId())) {
                ++$this->scoreA;
            } else {
                ++$this->scoreB;
            }
        }
    }

    /** Refuse le saut d'état et rend l'heure du passage. */
    private function transitionTo(DuelStatus $target): \DateTimeImmutable
    {
        if (!$this->status->canGoTo($target)) {
            throw new InvalidDuel(\sprintf('Un duel « %s » ne passe pas « %s ».', $this->status->value, $target->value));
        }

        $this->status = $target;

        return new \DateTimeImmutable();
    }

    public function opposes(Participant $participant): bool
    {
        return $this->participantA->getId()->equals($participant->getId())
            || ($this->participantB?->getId()->equals($participant->getId()) ?? false);
    }
}
