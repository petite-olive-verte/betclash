<?php

declare(strict_types=1);

namespace App\Module\Teams\Entity;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Teams\Domain\TeamRankingRow;
use App\Module\Teams\Repository\TeamRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Une équipe du dimanche (doc/02-base-de-donnees.md §5).
 *
 * Elle naît **avec son capitaine**, et le capitaine est membre de sa propre
 * équipe : l'artboard « Maître · Draft » l'affiche « Alice · cap. » en tête
 * des membres, et MVP-21 crédite `team_match_won` à *chaque membre* de
 * l'équipe gagnante — un capitaine hors de sa liste ne toucherait pas sa
 * prime.
 *
 * Le nom est **dérivé du capitaine puis figé**, et non recalculé à
 * l'affichage : la salle apprend « l'équipe d'Alice » en début de soirée, et
 * ce nom ne doit pas bouger quand la composition bouge.
 *
 * L'équipe **ne porte pas** sa collection de membres. Une `OneToMany` chargée
 * avant une affectation reste telle quelle après elle : le mur repeint sur un
 * `MasterScreenChanged` juste après l'écriture, et il montrerait la
 * composition d'avant. Les membres se lisent donc par leur dépôt, à la
 * demande.
 *
 * Pas de colonne `color`, que doc/02 §5 prévoit pourtant : rien ne dit d'où
 * sortirait sa valeur — ni `TeamsConfig`, ni un token de `assets/styles/`, et
 * l'artboard ne peint pas quatre couleurs. design/README.md demande de
 * signaler un token manquant plutôt que de l'inventer (MVP-20).
 */
#[ORM\Entity(repositoryClass: TeamRepository::class)]
#[ORM\Table(name: 'team_team')]
#[ORM\UniqueConstraint(name: 'uniq_team_team_seed', columns: ['event_id', 'seed'])]
class Team
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Event::class)]
    #[ORM\JoinColumn(name: 'event_id', nullable: false, onDelete: 'CASCADE')]
    private Event $event;

    #[ORM\Column(length: 60)]
    private string $name;

    #[ORM\ManyToOne(targetEntity: Participant::class)]
    #[ORM\JoinColumn(name: 'captain_id', nullable: false, onDelete: 'CASCADE')]
    private Participant $captain;

    /**
     * Le numéro de la case du formulaire, de 1 au nombre d'équipes formées :
     * il ordonne les colonnes du mur. Les cases arrivent pré-remplies dans l'ordre du
     * classement, donc il le suit — jusqu'à ce que le commissaire les
     * réordonne, ce qu'il a le droit de faire.
     */
    #[ORM\Column(type: Types::SMALLINT)]
    private int $seed;

    /**
     * Le classement par équipe, que MVP-21 écrira au règlement des matchs.
     * Les colonnes sont posées ici parce que doc/02 §5 les définit et que leur
     * valeur à la création est connue : zéro.
     */
    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 0])]
    private int $points = 0;

    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 0])]
    private int $wins = 0;

    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 0])]
    private int $losses = 0;

    #[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(Event $event, Participant $captain, int $seed)
    {
        $this->id = Uuid::v7();
        $this->event = $event;
        $this->captain = $captain;
        $this->seed = $seed;
        $this->name = \sprintf('Équipe %s', $captain->getNickname());
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getCaptain(): Participant
    {
        return $this->captain;
    }

    /** Le capitaine, tel qu'un écran l'identifie — sans traverser l'entité. */
    public function getCaptainId(): string
    {
        return $this->captain->getId()->toRfc4122();
    }

    public function getSeed(): int
    {
        return $this->seed;
    }

    public function getPoints(): int
    {
        return $this->points;
    }

    public function getWins(): int
    {
        return $this->wins;
    }

    public function getLosses(): int
    {
        return $this->losses;
    }

    /**
     * Le bilan de l'équipe, réécrit à chaque match réglé (MVP-21).
     *
     * Il se **remplace**, il ne s'incrémente pas : `RecomputeTeamRanking`
     * rejoue tous les matchs réglés à chaque verdict, et un compteur qu'on
     * pousse d'un cran se tromperait en silence le jour où un match est
     * annulé après coup.
     */
    public function record(TeamRankingRow $row): void
    {
        $this->points = $row->points;
        $this->wins = $row->wins;
        $this->losses = $row->losses;
    }
}
