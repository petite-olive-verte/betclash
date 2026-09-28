<?php

declare(strict_types=1);

namespace App\Module\Titles\Entity;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Titles\Domain\TitleKey;
use App\Module\Titles\Domain\TitleStanding;
use App\Module\Titles\Domain\TitleStatus;
use App\Module\Titles\Repository\TitleRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Une distinction de la remise des prix (MVP-24,
 * doc/02-base-de-donnees.md §titre).
 *
 * Le **libellé est copié** au lieu d'être relu depuis `TitleKey` à
 * l'affichage : renommer un titre l'an prochain ne doit pas réécrire une
 * cérémonie déjà tenue.
 *
 * Deux colonnes de vainqueur, toutes deux nullables : quatre titres couronnent
 * un participant, l'équipe championne couronne une équipe, et un titre que
 * personne n'a mérité n'en a aucun. Le vainqueur n'est d'ailleurs qu'un
 * raccourci sur la première ligne du classement figé — c'est ce classement qui
 * fait foi, ex æquo compris.
 *
 * L'équipe est référencée **par identifiant**, sans association : elle vit dans
 * un autre module (doc/01-architecture.md §3.4).
 *
 * @phpstan-import-type StandingRow from TitleStanding
 */
#[ORM\Entity(repositoryClass: TitleRepository::class)]
#[ORM\Table(name: 'title_title')]
#[ORM\UniqueConstraint(name: 'uniq_title_title_cle', columns: ['event_id', 'key'])]
#[ORM\Index(name: 'idx_title_title_position', columns: ['event_id', 'position'])]
class Title
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Event::class)]
    #[ORM\JoinColumn(name: 'event_id', nullable: false, onDelete: 'CASCADE')]
    private Event $event;

    #[ORM\Column(name: 'key', type: Types::STRING, length: 32, enumType: TitleKey::class)]
    private TitleKey $key;

    #[ORM\Column(type: Types::STRING, length: 60)]
    private string $label;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $position;

    #[ORM\Column(type: Types::STRING, length: 16, enumType: TitleStatus::class)]
    private TitleStatus $status = TitleStatus::Pending;

    #[ORM\ManyToOne(targetEntity: Participant::class)]
    #[ORM\JoinColumn(name: 'winner_participant_id', nullable: true, onDelete: 'SET NULL')]
    private ?Participant $winnerParticipant = null;

    #[ORM\Column(name: 'winner_team_id', type: 'uuid', nullable: true)]
    private ?Uuid $winnerTeamId = null;

    /**
     * `jsonb`, comme la migration l'a écrit : c'est la base qui fait foi, et le
     * mapping qui s'aligne. Le déclarer `json` laissait
     * `doctrine:schema:validate` rouge sur une base migrée, et une migration
     * qui réécrirait la colonne pour rien n'a rien à faire en production à
     * trois semaines de l'évènement.
     *
     * @var list<StandingRow>
     */
    #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
    private array $standings = [];

    #[ORM\Column(name: 'computed_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $computedAt = null;

    #[ORM\Column(name: 'revealed_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $revealedAt = null;

    public function __construct(Event $event, TitleKey $key, int $position)
    {
        $this->id = Uuid::v7();
        $this->event = $event;
        $this->key = $key;
        $this->label = $key->label();
        $this->position = $position;
    }

    /**
     * Fige le classement du titre. Rejouable tant que rien n'est révélé : le
     * calcul se refait entier, il ne s'incrémente pas.
     *
     * @param list<TitleStanding> $standings
     */
    public function record(array $standings, ?Participant $winnerParticipant, ?Uuid $winnerTeamId, \DateTimeImmutable $at): void
    {
        $this->standings = \array_map(static fn (TitleStanding $row): array => $row->toArray(), $standings);
        $this->winnerParticipant = $winnerParticipant;
        $this->winnerTeamId = $winnerTeamId;
        $this->status = TitleStatus::Revealed === $this->status ? TitleStatus::Revealed : TitleStatus::Computed;
        $this->computedAt = $at;
    }

    /**
     * Découvre le titre devant la salle. Sans effet s'il l'est déjà : le desk
     * est un écran tactile au milieu d'une fête, et un double appui ne doit pas
     * brûler le titre suivant.
     */
    public function reveal(\DateTimeImmutable $at): bool
    {
        if (TitleStatus::Computed !== $this->status) {
            return false;
        }

        $this->status = TitleStatus::Revealed;
        $this->revealedAt = $at;

        return true;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getKey(): TitleKey
    {
        return $this->key;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getStatus(): TitleStatus
    {
        return $this->status;
    }

    public function isRevealed(): bool
    {
        return TitleStatus::Revealed === $this->status;
    }

    public function getWinnerParticipant(): ?Participant
    {
        return $this->winnerParticipant;
    }

    public function getWinnerTeamId(): ?Uuid
    {
        return $this->winnerTeamId;
    }

    /** @return list<TitleStanding> */
    public function getStandings(): array
    {
        return \array_map(
            static fn (array $row): TitleStanding => TitleStanding::fromArray($row),
            $this->standings,
        );
    }
}
