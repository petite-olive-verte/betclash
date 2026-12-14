<?php

declare(strict_types=1);

namespace App\Module\Teams\Entity;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Games\Contract\ScoringMode;
use App\Module\Teams\Domain\Exception\InvalidTeamMatch;
use App\Module\Teams\Domain\TeamMatchStatus;
use App\Module\Teams\Repository\TeamMatchRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Deux équipes, un jeu, un rang dans l'ordre de passage
 * (doc/02-base-de-donnees.md §5).
 *
 * Il porte sa **phase**, et depuis #148 le tour d'équipes qui l'a posé. Un
 * match du round robin d'avant, posé d'un bloc à l'activation de la phase,
 * n'a pas de tour. `number` est l'ordre de passage sur la phase, continu d'un
 * tour au suivant, et il ne se joue qu'un match à
 * la fois — c'est ce que suppose la rotation `public = toutes les équipes −
 * {a, b}` de doc/03-flow-partie.md §6, et c'est ce qui laisse la moitié de la
 * salle parier.
 *
 * Le jeu n'est désigné que par son identifiant : `Games` est un autre module
 * (doc/01-architecture.md §3.4).
 *
 * Deux colonnes du §5 ne sont **pas** reprises :
 *
 * - un libellé de terrain : le §5 n'en donne pas au match, et il n'y en a
 *   qu'un à la fois ; la liste du greffier range par `number`. Le samedi n'en a
 *   plus non plus depuis #99, où le duel porte son rang de passage.
 * - `best_player_id` : elle ne sert que le marché annexe `best_player`, et
 *   doc/13-tickets.md §1 coupe les paris annexes. La garde du §6 (« saisi
 *   avant le règlement ») n'a donc plus de marché à servir. Même raison qui a
 *   fait refuser `team_team.color` à MVP-20 : rien ne la remplirait.
 *
 * Les points ne sont pas figés ici non plus, contrairement au duel : le §5 ne
 * leur donne pas de colonne, et le classement par équipe se recalcule entier
 * depuis les scores et le barème de l'édition.
 *
 * `legs_to_win` est **copié** de la configuration à l'annonce : le match reste
 * juste même si l'édition change de format en cours de route. `scoring` est
 * copié du jeu de la même façon (#277) : un match aux points porte dans
 * `score_a` et `score_b` le total de chaque équipe, saisi en un geste.
 */
#[ORM\Entity(repositoryClass: TeamMatchRepository::class)]
#[ORM\Table(name: 'team_match')]
#[ORM\UniqueConstraint(name: 'uniq_team_match_numero', columns: ['phase_id', 'number'])]
#[ORM\Index(name: 'idx_team_match_event_status', columns: ['event_id', 'status'])]
class TeamMatch
{
    /** Le plus haut total d'un match aux points (ADR-058) : trois chiffres au desk. */
    public const int MAX_POINTS = 999;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Event::class)]
    #[ORM\JoinColumn(name: 'event_id', nullable: false, onDelete: 'CASCADE')]
    private Event $event;

    #[ORM\ManyToOne(targetEntity: Phase::class)]
    #[ORM\JoinColumn(name: 'phase_id', nullable: false, onDelete: 'CASCADE')]
    private Phase $phase;

    /**
     * Le tour d'équipes qui l'a posé (#148). Nul pour un match du round robin
     * d'avant, que l'activation de la phase posait d'un bloc.
     */
    #[ORM\ManyToOne(targetEntity: TeamRound::class, inversedBy: 'matches')]
    #[ORM\JoinColumn(name: 'round_id', nullable: true, onDelete: 'CASCADE')]
    private ?TeamRound $round;

    /** L'ordre de passage sur la phase, continu d'un tour au suivant. */
    #[ORM\Column(type: Types::SMALLINT)]
    private int $number;

    #[ORM\ManyToOne(targetEntity: Team::class)]
    #[ORM\JoinColumn(name: 'team_a_id', nullable: false, onDelete: 'CASCADE')]
    private Team $teamA;

    #[ORM\ManyToOne(targetEntity: Team::class)]
    #[ORM\JoinColumn(name: 'team_b_id', nullable: false, onDelete: 'CASCADE')]
    private Team $teamB;

    /** Un jeu du catalogue, sans clé étrangère : c'est un autre module. */
    #[ORM\Column(name: 'game_id', type: UuidType::NAME)]
    private Uuid $gameId;

    #[ORM\Column(length: 16, enumType: TeamMatchStatus::class)]
    private TeamMatchStatus $status = TeamMatchStatus::Announced;

    #[ORM\Column(name: 'legs_to_win', type: Types::SMALLINT)]
    private int $legsToWin;

    /**
     * Ce que la rotation a relâché pour poser ce match, `rematch` quand les
     * deux équipes se sont déjà rencontrées. Une liste de chaînes, comme
     * `duel_duel.relaxations` (ADR-018 item 3).
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON, options: ['default' => '[]'])]
    private array $relaxations;

    /** Comment il se gagne, copié du jeu à l'annonce (#277). */
    #[ORM\Column(length: 16, enumType: ScoringMode::class, options: ['default' => 'legs'])]
    private ScoringMode $scoring;

    /** @var Collection<int, TeamMatchLeg> */
    #[ORM\OneToMany(targetEntity: TeamMatchLeg::class, mappedBy: 'match', cascade: ['persist'], orphanRemoval: true)]
    private Collection $legs;

    #[ORM\ManyToOne(targetEntity: Team::class)]
    #[ORM\JoinColumn(name: 'winner_team_id', nullable: true, onDelete: 'SET NULL')]
    private ?Team $winner = null;

    #[ORM\Column(name: 'score_a', type: Types::SMALLINT, options: ['default' => 0])]
    private int $scoreA = 0;

    #[ORM\Column(name: 'score_b', type: Types::SMALLINT, options: ['default' => 0])]
    private int $scoreB = 0;

    /**
     * Le jeu du match ouvre-t-il des paris (#276) ? Sans eux, pas de moment
     * des paris : le match se lance directement (#294).
     */
    #[ORM\Column(name: 'opens_bets', type: Types::BOOLEAN, options: ['default' => true])]
    private bool $opensBets;

    /**
     * Quand le desk a ouvert les paris au mur (#294) : le marché du match
     * n'ouvre qu'à ce moment-là, plus à la publication du tour.
     */
    #[ORM\Column(name: 'bets_opened_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $betsOpenedAt = null;

    #[ORM\Column(name: 'started_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $startedAt = null;

    #[ORM\Column(name: 'settled_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $settledAt = null;

    #[ORM\Column(name: 'cancelled_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $cancelledAt = null;

    #[ORM\Column(name: 'cancel_reason', type: Types::TEXT, nullable: true)]
    private ?string $cancelReason = null;

    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER)]
    private int $version = 1;

    /**
     * @param list<string> $relaxations
     */
    public function __construct(
        Phase $phase,
        int $number,
        Team $teamA,
        Team $teamB,
        Uuid $gameId,
        int $legsToWin,
        ?TeamRound $round = null,
        array $relaxations = [],
        ScoringMode $scoring = ScoringMode::Legs,
        bool $opensBets = true,
    ) {
        if ($teamA->getId()->equals($teamB->getId())) {
            throw new InvalidTeamMatch('Un match oppose deux équipes, pas une équipe à elle-même.');
        }

        if ($legsToWin < 1) {
            throw new InvalidTeamMatch(\sprintf('Un match se gagne en au moins une manche, pas %d.', $legsToWin));
        }

        $this->id = Uuid::v7();
        $this->event = $phase->getEvent();
        $this->phase = $phase;
        $this->number = $number;
        $this->teamA = $teamA;
        $this->teamB = $teamB;
        $this->gameId = $gameId;
        $this->legsToWin = $legsToWin;
        $this->round = $round;
        $this->relaxations = $relaxations;
        $this->scoring = $scoring;
        $this->opensBets = $opensBets;
        $this->legs = new ArrayCollection();

        $round?->addMatch($this);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getPhase(): Phase
    {
        return $this->phase;
    }

    public function getRound(): ?TeamRound
    {
        return $this->round;
    }

    public function getNumber(): int
    {
        return $this->number;
    }

    /** @return list<string> */
    public function getRelaxations(): array
    {
        return $this->relaxations;
    }

    public function getTeamA(): Team
    {
        return $this->teamA;
    }

    public function getTeamB(): Team
    {
        return $this->teamB;
    }

    public function getGameId(): Uuid
    {
        return $this->gameId;
    }

    public function getStatus(): TeamMatchStatus
    {
        return $this->status;
    }

    /**
     * Le coup d'envoi, donné au desk (#277) : « Fermer les paris et lancer
     * le match » (#294). Il ferme le guichet ; un match en manches peut aussi
     * démarrer à sa première manche, sans ce geste.
     */
    public function kickOff(): void
    {
        $this->start();
    }

    public function opensBets(): bool
    {
        return $this->opensBets;
    }

    public function getBetsOpenedAt(): ?\DateTimeImmutable
    {
        return $this->betsOpenedAt;
    }

    /** Le moment des paris (#294) : ouvert par le desk, le match pas encore lancé. */
    public function isTakingBets(): bool
    {
        return null !== $this->betsOpenedAt && TeamMatchStatus::Announced === $this->status;
    }

    /**
     * Ouvrir les paris du match, au mur (#294). Seulement avant le lancement,
     * une seule fois, sur un jeu qui en ouvre, et pas pendant qu'un autre
     * match se joue : le mur quitterait son score, puis son verdict reprendrait
     * le mur et ferait tomber l'appel à parier des téléphones.
     *
     * @param list<self> $ofTheEvent les matchs de la partie
     *
     * @throws InvalidTeamMatch
     */
    public function openBets(array $ofTheEvent): void
    {
        if (!$this->opensBets) {
            throw new InvalidTeamMatch('Ce jeu se joue sans paris : lance le match directement.');
        }

        if (TeamMatchStatus::Cancelled === $this->status) {
            throw new InvalidTeamMatch('Ce match est annulé : ses paris ne s\'ouvrent plus.');
        }

        if (TeamMatchStatus::Announced !== $this->status) {
            throw new InvalidTeamMatch('Ce match est lancé : ses paris ne s\'ouvrent plus.');
        }

        if (null !== $this->betsOpenedAt) {
            throw new InvalidTeamMatch('Les paris de ce match sont déjà ouverts.');
        }

        foreach ($ofTheEvent as $other) {
            if (TeamMatchStatus::Running === $other->status && !$other->id->equals($this->id)) {
                throw new InvalidTeamMatch(\sprintf('Le match %d se joue encore : ouvre ces paris quand il est fini.', $other->number));
            }
        }

        $this->betsOpenedAt = new \DateTimeImmutable();
    }

    /** Le desk peut-il encore ouvrir les paris de ce match ? (#294) */
    public function canOpenBets(): bool
    {
        return $this->opensBets && TeamMatchStatus::Announced === $this->status && null === $this->betsOpenedAt;
    }

    /**
     * Un match avec paris ne se saisit qu'une fois lancé : sa saisie attend le
     * moment des paris, puis « Fermer les paris et lancer le match » (#294).
     * Sans ça, une première manche saisie trop tôt lancerait un match sur
     * lequel personne n'a pu parier.
     */
    public function waitsForKickOff(): bool
    {
        return $this->opensBets && TeamMatchStatus::Announced === $this->status;
    }

    public function getScoring(): ScoringMode
    {
        return $this->scoring;
    }

    /** Réglé à égalité de points : le départage a désigné le vainqueur (#277). */
    public function wonOnTiebreak(): bool
    {
        return TeamMatchStatus::Settled === $this->status && $this->scoreA === $this->scoreB;
    }

    public function getLegsToWin(): int
    {
        return $this->legsToWin;
    }

    /**
     * Les manches dans leur ordre de saisie.
     *
     * @return list<TeamMatchLeg>
     */
    public function getLegs(): array
    {
        $legs = $this->legs->toArray();

        \usort($legs, static fn (TeamMatchLeg $a, TeamMatchLeg $b): int => $a->getNumber() <=> $b->getNumber());

        return $legs;
    }

    /** @internal appelé par `TeamMatchLeg::__construct` */
    public function addLeg(TeamMatchLeg $leg): void
    {
        if (!$this->legs->contains($leg)) {
            $this->legs->add($leg);
        }
    }

    public function getWinner(): ?Team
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

    public function getVersion(): int
    {
        return $this->version;
    }

    /**
     * Le coup d'envoi, appelé par la première manche : le greffier n'a pas de
     * bouton « démarrer », et c'est ce qui ferme le guichet
     * (doc/06-paris-et-cotes.md §2).
     */
    public function start(): void
    {
        $this->startedAt = $this->transitionTo(TeamMatchStatus::Running);
    }

    /**
     * Une manche de plus au compteur de l'équipe qui vient de la gagner.
     *
     * Ni un match qu'on n'a pas démarré, ni un match réglé n'accepte de
     * saisie ; une manche au-delà du format non plus — le desk aurait raté un
     * règlement.
     */
    public function recordLeg(Team $winner, ?Participant $recordedBy = null): TeamMatchLeg
    {
        if (TeamMatchStatus::Running !== $this->status) {
            throw new InvalidTeamMatch(\sprintf('Un match « %s » ne prend pas de manche.', $this->status->value));
        }

        if (ScoringMode::Legs !== $this->scoring) {
            throw new InvalidTeamMatch('Ce match ne se joue pas en manches : saisis le score de chaque équipe.');
        }

        if ($this->isDecided()) {
            throw new InvalidTeamMatch('Ce match est joué : il reste à confirmer le résultat, pas à saisir une manche.');
        }

        if (!$this->opposes($winner)) {
            throw new InvalidTeamMatch('Cette équipe ne joue pas ce match.');
        }

        $leg = new TeamMatchLeg($this, \count($this->legs) + 1, $winner, $recordedBy);
        $this->tally();

        return $leg;
    }

    /**
     * Le geste de rattrapage du greffier : la dernière manche saisie n'a
     * jamais eu lieu. Il s'arrête au règlement — défaire un match réglé
     * reprendrait des jetons déjà payés, et c'est une annulation.
     */
    public function undoLastLeg(): TeamMatchLeg
    {
        if (TeamMatchStatus::Running !== $this->status) {
            throw new InvalidTeamMatch(\sprintf('Un match « %s » n\'a pas de manche à reprendre.', $this->status->value));
        }

        $legs = $this->getLegs();
        $last = \end($legs);

        if (!$last instanceof TeamMatchLeg) {
            throw new InvalidTeamMatch('Aucune manche n\'a encore été saisie sur ce match.');
        }

        $this->legs->removeElement($last);
        $this->tally();

        return $last;
    }

    /** Une équipe a-t-elle atteint le nombre de manches gagnantes du format ? */
    public function isDecided(): bool
    {
        return \max($this->scoreA, $this->scoreB) >= $this->legsToWin;
    }

    /**
     * Cette manche-là serait-elle la dernière ? C'est ce qui distingue un
     * appui de plus d'un verdict, donc ce qui mène à l'écran de confirmation.
     */
    public function wouldDecide(Team $winner): bool
    {
        $score = $winner->getId()->equals($this->teamA->getId()) ? $this->scoreA : $this->scoreB;

        return $score + 1 >= $this->legsToWin;
    }

    /** Celle qui mène, ou personne quand les deux sont à égalité. */
    public function getLeader(): ?Team
    {
        if ($this->scoreA === $this->scoreB) {
            return null;
        }

        return $this->scoreA > $this->scoreB ? $this->teamA : $this->teamB;
    }

    /** Le verdict : l'équipe qui mène l'emporte. */
    public function settle(): void
    {
        if (!$this->isDecided()) {
            throw new InvalidTeamMatch(\sprintf('Ce match en est à %d–%d : il se joue en %d manches gagnantes.', $this->scoreA, $this->scoreB, $this->legsToWin));
        }

        $this->settledAt = $this->transitionTo(TeamMatchStatus::Settled);
        $this->winner = $this->getLeader();
    }

    /**
     * Le verdict d'un match aux points (#277) : le total de chaque équipe, en
     * un geste, et le plus haut gagne. À égalité, le départage désigne le
     * vainqueur et le score reste tel quel, 18–18.
     *
     * @throws InvalidTeamMatch hors du mode points, hors d'un match en cours,
     *                          un total hors bornes, une égalité sans départage
     */
    public function settleOnPoints(int $scoreA, int $scoreB, ?Team $tiebreak = null): void
    {
        if (ScoringMode::Points !== $this->scoring) {
            throw new InvalidTeamMatch('Ce match ne se joue pas aux points : saisis ses manches une à une.');
        }

        if (TeamMatchStatus::Running !== $this->status) {
            throw new InvalidTeamMatch(\sprintf('Un match « %s » ne prend pas de score.', $this->status->value));
        }

        foreach ([$scoreA, $scoreB] as $score) {
            if ($score < 0 || $score > self::MAX_POINTS) {
                throw new InvalidTeamMatch(\sprintf('Un total va de 0 à %d points.', self::MAX_POINTS));
            }
        }

        $winner = $this->winnerOnPoints($scoreA, $scoreB, $tiebreak);

        if (!$winner instanceof Team) {
            throw new InvalidTeamMatch(\sprintf('Égalité %d–%d : dis quelle équipe a gagné le départage.', $scoreA, $scoreB));
        }

        $this->scoreA = $scoreA;
        $this->scoreB = $scoreB;
        $this->settledAt = $this->transitionTo(TeamMatchStatus::Settled);
        $this->winner = $winner;
    }

    /**
     * Qui gagnerait sur ces totaux : le plus haut, ou à égalité l'équipe du
     * départage, ou personne tant qu'elle n'est pas désignée. C'est la
     * question que l'écran de confirmation pose avant d'écrire.
     *
     * @throws InvalidTeamMatch une équipe de départage qui ne joue pas ce match
     */
    public function winnerOnPoints(int $scoreA, int $scoreB, ?Team $tiebreak = null): ?Team
    {
        if ($scoreA !== $scoreB) {
            return $scoreA > $scoreB ? $this->teamA : $this->teamB;
        }

        if ($tiebreak instanceof Team && !$this->opposes($tiebreak)) {
            throw new InvalidTeamMatch('Cette équipe ne joue pas ce match.');
        }

        return $tiebreak;
    }

    /**
     * Le commissaire arrête le match, ou la phase se ferme sur lui. Le motif
     * est obligatoire et public.
     *
     * Un match **réglé** n'est pas de ce ressort : reprendre des gains déjà
     * versés passe par la commande console (doc/13-tickets.md §1).
     */
    public function cancel(string $reason): void
    {
        $reason = \trim($reason);

        if ('' === $reason) {
            throw new InvalidTeamMatch('Une annulation sans motif ne se justifie pas : dis pourquoi.');
        }

        if (TeamMatchStatus::Settled === $this->status) {
            throw new InvalidTeamMatch('Ce match est réglé : son annulation reprend des gains déjà versés, et passe par la commande console (MVP-26).');
        }

        $this->cancelledAt = $this->transitionTo(TeamMatchStatus::Cancelled);
        $this->cancelReason = \mb_substr($reason, 0, 500);
    }

    public function opposes(Team $team): bool
    {
        return $this->teamA->getId()->equals($team->getId()) || $this->teamB->getId()->equals($team->getId());
    }

    /** Le score se relit des manches : il n'est jamais incrémenté à l'aveugle. */
    private function tally(): void
    {
        $this->scoreA = 0;
        $this->scoreB = 0;

        foreach ($this->legs as $leg) {
            if ($leg->getWinner()->getId()->equals($this->teamA->getId())) {
                ++$this->scoreA;
            } else {
                ++$this->scoreB;
            }
        }
    }

    /** Refuse le saut d'état et rend l'heure du passage. */
    private function transitionTo(TeamMatchStatus $target): \DateTimeImmutable
    {
        if (!$this->status->canGoTo($target)) {
            throw new InvalidTeamMatch(\sprintf('Un match « %s » ne passe pas « %s ».', $this->status->value, $target->value));
        }

        $this->status = $target;

        return new \DateTimeImmutable();
    }
}
