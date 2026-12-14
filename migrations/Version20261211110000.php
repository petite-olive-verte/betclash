<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Un match d'équipe porte le mode de score de son jeu (#277). Les matchs
 * existants se jouent en manches gagnantes.
 */
final class Version20261211110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Le mode de score d\'un match d\'équipe : team_match.scoring (#277)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE team_match ADD scoring VARCHAR(16) DEFAULT 'legs' NOT NULL");
        $this->addSql("ALTER TABLE team_match ADD CONSTRAINT chk_team_match_scoring CHECK (scoring IN ('legs', 'points', 'last_standing'))");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE team_match DROP CONSTRAINT chk_team_match_scoring');
        $this->addSql('ALTER TABLE team_match DROP scoring');
    }
}
