<?php

declare(strict_types=1);

namespace App\Module\Betting\Service;

use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\Market;
use App\Module\Core\Entity\Participant;
use App\Module\Teams\Contract\TeamReaderInterface;

/**
 * « Ce marché est-il le sien ? » — la question que se posent le service qui
 * refuse la mise et l'écran qui grise les tuiles
 * (doc/06-paris-et-cotes.md §5).
 *
 * Elle vit ici, et pas sur `Market`, parce qu'elle n'a pas la même réponse
 * selon le sujet. Un marché de duel porte ses deux joueurs dans ses camps :
 * l'entité sait répondre seule. Un marché de match d'équipe ne porte que deux
 * `ref_team_id`, et rien dedans ne dit qui est membre de quoi — il faut le
 * demander à Teams, ce qu'une entité Doctrine n'a pas à faire.
 *
 * Un seul point d'entrée, à dessein : la garde de `PlaceBet` et le grisé de la
 * page marché doivent dire la même chose. Une réponse qui différerait, c'est
 * un joueur qui découvre la règle en la heurtant.
 */
final readonly class MarketRoster
{
    public function __construct(private TeamReaderInterface $teams)
    {
    }

    public function involves(Market $market, Participant $participant): bool
    {
        if (SubjectType::TeamMatch !== $market->getSubjectType()) {
            return $market->involves($participant->getId());
        }

        $team = $this->teams->teamIdOf($market->getEvent(), $participant->getId());

        if (null === $team) {
            // Sans équipe, on est du public — et le public parie, c'est même
            // tout l'intérêt du dimanche (doc/12-glossaire.md, « Rotation »).
            return false;
        }

        foreach ($market->getOutcomes() as $outcome) {
            if ($outcome->getRefTeamId()?->toRfc4122() === $team) {
                return true;
            }
        }

        return false;
    }
}
