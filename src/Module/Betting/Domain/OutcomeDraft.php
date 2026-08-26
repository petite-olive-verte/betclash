<?php

declare(strict_types=1);

namespace App\Module\Betting\Domain;

use App\Module\Betting\Domain\Exception\InvalidMarket;
use Symfony\Component\Uid\Uuid;

/**
 * Un camp, tel qu'on le commande à l'ouverture d'un marché — avant qu'il ait
 * une ligne en base (doc/02-base-de-donnees.md §6, `bet_outcome`).
 *
 * Value object pur : il permet à `OpenMarket` de recevoir « Alice contre Bob »
 * sans que l'appelant ait à fabriquer des entités Doctrine, et il refuse tout
 * de suite un libellé que la colonne tronquerait.
 */
final readonly class OutcomeDraft
{
    /** La largeur de `bet_outcome.label` : « Alice », « 2–0 », « Écart ≥ 2 ». */
    public const int LIBELLE_MAX = 40;

    private function __construct(
        public string $label,
        public ?Uuid $refParticipantId = null,
        public ?Uuid $refTeamId = null,
        public ?string $refValue = null,
    ) {
        if ('' === \trim($label)) {
            throw new InvalidMarket('Un camp a besoin d\'un libellé.');
        }

        if (\mb_strlen($label) > self::LIBELLE_MAX) {
            throw new InvalidMarket(\sprintf('Le libellé d\'un camp dépasse %d caractères : « %s ».', self::LIBELLE_MAX, $label));
        }
    }

    /** Le camp d'un joueur : le marché `winner` d'un duel en compte deux. */
    public static function joueur(string $label, Uuid $participantId): self
    {
        return new self($label, refParticipantId: $participantId);
    }

    /** Le camp d'une équipe : le marché `winner` d'un match du dimanche. */
    public static function equipe(string $label, Uuid $teamId): self
    {
        return new self($label, refTeamId: $teamId);
    }
}
