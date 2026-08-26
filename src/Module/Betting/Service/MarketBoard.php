<?php

declare(strict_types=1);

namespace App\Module\Betting\Service;

use App\Module\Betting\Domain\Board;
use App\Module\Betting\Entity\Market;

/**
 * Le tableau d'un marché, prêt à poser sur les tuiles (MVP-11).
 *
 * Un seul endroit lit les cagnottes et les traduit en lignes : la page joueur
 * au chargement, et le publisher qui repousse les cotes à chaque mise. Les
 * deux doivent montrer exactement la même chose, sinon un téléphone resté
 * ouvert et un téléphone qui recharge n'affichent pas la même cote.
 */
final readonly class MarketBoard
{
    public function __construct(private MarketPools $pools)
    {
    }

    public function of(Market $market): Board
    {
        $labels = [];

        foreach ($market->getOutcomes() as $outcome) {
            $labels[$outcome->getId()->toRfc4122()] = $outcome->getLabel();
        }

        return Board::fromOdds($this->pools->odds($market), $labels);
    }
}
