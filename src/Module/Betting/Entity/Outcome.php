<?php

declare(strict_types=1);

namespace App\Module\Betting\Entity;

use App\Module\Betting\Domain\OutcomeDraft;
use App\Module\Betting\Repository\OutcomeRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Un camp : une option sur laquelle miser — « Alice », « 2–0 », « Bob meilleur
 * joueur » (doc/12-glossaire.md, doc/02-base-de-donnees.md §6).
 *
 * Son total misé n'est **pas** stocké : il se somme des mises actives et de
 * l'apport de la maison, rattaché au camp et non au marché pour qu'on sache de
 * quel côté l'amorce est tombée.
 */
#[ORM\Entity(repositoryClass: OutcomeRepository::class)]
#[ORM\Table(name: 'bet_outcome')]
#[ORM\Index(name: 'idx_bet_outcome_market', columns: ['market_id', 'position'])]
class Outcome
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Market::class, inversedBy: 'outcomes')]
    #[ORM\JoinColumn(name: 'market_id', nullable: false, onDelete: 'CASCADE')]
    private Market $market;

    #[ORM\Column(length: 40)]
    private string $label;

    /** Le joueur du camp, pour un `winner` de duel : un identifiant, pas une association. */
    #[ORM\Column(name: 'ref_participant_id', type: UuidType::NAME, nullable: true)]
    private ?Uuid $refParticipantId;

    #[ORM\Column(name: 'ref_team_id', type: UuidType::NAME, nullable: true)]
    private ?Uuid $refTeamId;

    /** `"2-0"` pour un score exact, `">=2"` pour un écart. */
    #[ORM\Column(name: 'ref_value', length: 20, nullable: true)]
    private ?string $refValue;

    #[ORM\Column(type: 'smallint')]
    private int $position;

    public function __construct(Market $market, OutcomeDraft $outcome, int $position)
    {
        $this->id = Uuid::v7();
        $this->market = $market;
        $this->label = $outcome->label;
        $this->refParticipantId = $outcome->refParticipantId;
        $this->refTeamId = $outcome->refTeamId;
        $this->refValue = $outcome->refValue;
        $this->position = $position;
        $market->addOutcome($this);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getMarket(): Market
    {
        return $this->market;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getRefParticipantId(): ?Uuid
    {
        return $this->refParticipantId;
    }

    public function getRefTeamId(): ?Uuid
    {
        return $this->refTeamId;
    }

    public function getRefValue(): ?string
    {
        return $this->refValue;
    }

    public function getPosition(): int
    {
        return $this->position;
    }
}
