<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Le draft fait partie de la phase des équipes (ADR-047) : le type de phase
 * `draft` disparaît des programmes déjà écrits.
 *
 * Une phase `draft` seule de son espèce devient la phase d'équipes. Quand la
 * partie en a déjà une, le draft s'en va ; s'il était actif, c'est elle qui
 * prend la main, pour que la partie ne reste pas sans phase en cours.
 */
final class Version20261002090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Le draft rejoint la phase des équipes : plus de core_phase.kind = draft';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE core_phase SET kind = 'team_matches'
            WHERE kind = 'draft'
              AND NOT EXISTS (SELECT 1 FROM core_phase other WHERE other.event_id = core_phase.event_id AND other.kind IN ('draft', 'team_matches') AND other.id <> core_phase.id)
            SQL);

        $this->addSql('CREATE TEMPORARY TABLE draft_gone AS SELECT event_id, bool_or(status = \'active\') AS was_active FROM core_phase WHERE kind = \'draft\' GROUP BY event_id');
        $this->addSql('DELETE FROM core_phase WHERE kind = \'draft\'');

        // Une partie restée sans phase d'équipes — deux drafts, aucun match —
        // n'a plus rien à activer : la sous-requête ne rend rien, et c'est bien.
        $this->addSql(<<<'SQL'
            UPDATE core_phase SET status = 'active'
            WHERE id IN (
                SELECT DISTINCT ON (phase.event_id) phase.id
                FROM core_phase phase
                JOIN draft_gone ON draft_gone.event_id = phase.event_id AND draft_gone.was_active
                WHERE phase.kind = 'team_matches' AND phase.status = 'pending'
                ORDER BY phase.event_id, phase.position
            )
            SQL);

        // Les rangs se resserrent, en deux temps : l'unicité (event_id,
        // position) se vérifie ligne à ligne.
        $this->addSql('UPDATE core_phase SET position = position + 1000 WHERE event_id IN (SELECT event_id FROM draft_gone)');
        $this->addSql(<<<'SQL'
            UPDATE core_phase SET position = ranked.rank
            FROM (SELECT id, ROW_NUMBER() OVER (PARTITION BY event_id ORDER BY position) AS rank FROM core_phase WHERE event_id IN (SELECT event_id FROM draft_gone)) ranked
            WHERE ranked.id = core_phase.id
            SQL);
        $this->addSql('DROP TABLE draft_gone');
    }

    public function down(Schema $schema): void
    {
        // Rien à défaire : une phase de draft retirée ne se réinvente pas.
    }
}
