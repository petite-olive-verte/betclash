<?php

declare(strict_types=1);

namespace App\Module\Organizer\Domain;

use App\Module\Core\Domain\PhaseKind;
use App\Module\Organizer\Domain\Exception\InvalidSetup;

/**
 * Une phase telle que l'organisateur la prévoit à l'étape 2 de l'assistant
 * (#172) : ce qu'elle déclenche, son libellé, son heure. Elle ne devient une
 * `Phase` qu'à l'enregistrement.
 */
final readonly class PhasePlan
{
    /** La largeur de `core_phase.label`. */
    public const int LABEL_MAX_LENGTH = 60;

    public string $label;

    public function __construct(
        public PhaseKind $kind,
        string $label,
        public ?\DateTimeImmutable $startsAt,
    ) {
        $label = \trim($label);

        if ('' === $label) {
            throw new InvalidSetup('Chaque phase a un libellé : c\'est lui que la salle lit au programme.');
        }

        if (\mb_strlen($label) > self::LABEL_MAX_LENGTH) {
            throw new InvalidSetup(\sprintf('Le libellé « %s » dépasse %d caractères.', $label, self::LABEL_MAX_LENGTH));
        }

        $this->label = $label;
    }

    /** Le libellé que reçoit une phase qu'on vient d'ajouter. */
    public static function labelFor(PhaseKind $kind): string
    {
        return match ($kind) {
            PhaseKind::Slogans => 'Slogans',
            PhaseKind::Duels => 'Duels',
            PhaseKind::TeamMatches => 'Matchs d\'équipe',
            PhaseKind::Vote => 'Vote du meilleur jeu',
            PhaseKind::SloganVote => 'Vote du slogan',
            PhaseKind::Ceremony => 'Remise des prix',
            PhaseKind::Free => 'Temps libre',
        };
    }
}
