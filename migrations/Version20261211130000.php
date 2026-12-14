<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Le slogan d'une équipe (#279, ADR-060).
 */
final class Version20261211130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Le slogan d\'équipe : team_team.slogan (#279)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE team_team ADD slogan VARCHAR(140) DEFAULT NULL');
        $this->addSql('ALTER TABLE team_team ADD slogan_written_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE team_team DROP slogan');
        $this->addSql('ALTER TABLE team_team DROP slogan_written_at');
    }
}
