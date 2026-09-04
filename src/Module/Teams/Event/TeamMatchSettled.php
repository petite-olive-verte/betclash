<?php

declare(strict_types=1);

namespace App\Module\Teams\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Le verdict d'un match d'équipe (doc/03-flow-partie.md §6).
 *
 * Betting en tire deux gestes : la prime `team_match_won` **à chaque membre**
 * de l'équipe gagnante, et le règlement du marché sur son camp. Les membres
 * ne voyagent pas ici : ils se lisent chez Teams au moment de payer, par son
 * contrat de lecture — un évènement qui les porterait figerait une
 * composition que le commissaire peut encore corriger.
 */
final readonly class TeamMatchSettled
{
    public function __construct(
        public Uuid $teamMatchId,
        public Uuid $eventId,
        public Uuid $winnerTeamId,
        public string $winnerName,
        public Uuid $loserTeamId,
        public int $winnerLegs,
        public int $loserLegs,
    ) {
    }
}
