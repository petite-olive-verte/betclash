<?php

declare(strict_types=1);

namespace App\Module\Teams\Contract;

use App\Module\Core\Entity\Event;
use Symfony\Component\Uid\Uuid;

/**
 * Ce que Teams laisse lire de ses équipes (doc/01-architecture.md §3.4).
 *
 * Il existe parce que `Core\Service\MasterScreen` compose le mur et n'a pas le
 * droit de toucher aux entités d'un autre module. Qu'il serve aussi MVP-21 est
 * un effet, pas une raison.
 */
interface TeamReaderInterface
{
    /** @return list<ComposedTeam> par rang de capitaine */
    public function teams(Event $event): array;

    /**
     * Les joueurs composables qu'aucune équipe n'a pris : le bandeau
     * « restants » de l'artboard, et le compte que le commissaire regarde
     * avant de passer à la suite.
     *
     * @return list<TeamPlayer>
     */
    public function unassigned(Event $event): array;

    /**
     * L'équipe d'un joueur, s'il en a une — son identifiant, rien de plus.
     *
     * C'est par elle que Betting refuse la mise d'un membre sur son propre
     * match (doc/06-paris-et-cotes.md §5, `OwnTeamMatch`) : un camp d'équipe
     * ne porte que `ref_team_id`, et sans cette lecture personne ne saurait
     * rattacher le parieur à l'un des deux camps.
     */
    public function teamIdOf(Event $event, Uuid $participantId): ?string;

    /**
     * Les membres d'une équipe, à cet instant.
     *
     * Betting s'en sert pour payer « chaque membre » du vainqueur
     * (doc/03-flow-partie.md §6). L'appartenance est lue **au règlement** : il
     * n'existe pas d'instantané de composition, et le commissaire peut
     * déplacer un joueur jusqu'au dernier moment.
     *
     * @return list<TeamPlayer>
     */
    public function membersOf(Event $event, string $teamId): array;

    /**
     * Le classement par équipe, de la première à la dernière
     * (doc/03-flow-partie.md §8).
     *
     * @return list<RankedTeam>
     */
    public function ranking(Event $event): array;
}
