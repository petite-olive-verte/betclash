<?php

declare(strict_types=1);

namespace App\Module\Core\Entity;

use App\Module\Core\Domain\Exception\InvalidPhase;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Domain\PhaseStatus;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Une tranche du programme, typée par ce qu'elle déclenche. Les phases sont
 * strictement séquentielles (doc/03-flow-partie.md §2).
 */
#[ORM\Entity]
#[ORM\Table(name: 'core_phase')]
#[ORM\UniqueConstraint(name: 'uniq_core_phase_position', columns: ['event_id', 'position'])]
// Une seule phase `active` par évènement (doc/02-base-de-donnees.md). Index
// partiel : `pending` et `closed` restent libres d'être aussi nombreuses
// qu'on veut. La garde vit dans la base, et pas seulement dans `ChangePhase` —
// un invariant de données ne se tient pas à bout de bras depuis un service.
//
// Le prédicat est écrit tel que Postgres le normalise, casts compris. C'est
// laid, et c'est voulu : le comparateur de schéma relit la définition stockée,
// et toute autre écriture — `status = 'active'` — lui ferait voir une
// différence à chaque `doctrine:schema:validate`, donc une CI rouge en
// permanence.
#[ORM\UniqueConstraint(name: 'uniq_core_phase_active', columns: ['event_id'], options: ['where' => "((status)::text = 'active'::text)"])]
class Phase
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Event::class, inversedBy: 'phases')]
    #[ORM\JoinColumn(name: 'event_id', nullable: false, onDelete: 'CASCADE')]
    private Event $event;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $position;

    #[ORM\Column(length: 16, enumType: PhaseKind::class)]
    private PhaseKind $kind;

    #[ORM\Column(length: 60)]
    private string $label;

    #[ORM\Column(length: 16, enumType: PhaseStatus::class)]
    private PhaseStatus $status = PhaseStatus::Pending;

    #[ORM\Column(name: 'starts_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $startsAt;

    /**
     * Réglages libres de la phase, par exemple la portée d'un scrutin.
     *
     * @var array<string, string>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $settings;

    /**
     * @param array<string, string> $settings
     */
    public function __construct(
        Event $event,
        int $position,
        PhaseKind $kind,
        string $label,
        ?\DateTimeImmutable $startsAt = null,
        array $settings = [],
    ) {
        $this->id = Uuid::v7();
        $this->event = $event;
        $this->position = $position;
        $this->kind = $kind;
        $this->label = $label;
        $this->startsAt = $startsAt;
        $this->settings = $settings;
        $event->addPhase($this);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getKind(): PhaseKind
    {
        return $this->kind;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getStatus(): PhaseStatus
    {
        return $this->status;
    }

    public function getStartsAt(): ?\DateTimeImmutable
    {
        return $this->startsAt;
    }

    /**
     * @return array<string, string>
     */
    public function getSettings(): array
    {
        return $this->settings;
    }

    /**
     * Le commissaire ouvre cette tranche du programme. Ce qu'elle déclenche —
     * les tours de duels, un scrutin, les tours d'équipes — est l'affaire des
     * modules qui écoutent (doc/03-flow-partie.md §2).
     */
    public function activate(): void
    {
        $this->transitionTo(PhaseStatus::Active);
    }

    /**
     * La tranche est close. Ce qu'elle laissait en suspens — un duel non joué,
     * un marché encore ouvert — tombe avec elle.
     */
    public function close(): void
    {
        $this->transitionTo(PhaseStatus::Closed);
    }

    public function isActive(): bool
    {
        return PhaseStatus::Active === $this->status;
    }

    /** Refuse le saut d'état : une phase ne se rouvre pas. */
    private function transitionTo(PhaseStatus $target): void
    {
        if (!$this->status->canGoTo($target)) {
            throw new InvalidPhase(\sprintf('Une phase « %s » ne passe pas « %s ».', $this->status->value, $target->value));
        }

        $this->status = $target;
    }
}
