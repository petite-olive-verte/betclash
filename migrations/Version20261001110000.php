<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * « Garder mon historique » (#194, ADR-046) : un participant se rattache à un
 * compte. Le compte disparu laisse le participant intact.
 */
final class Version20261001110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Le compte d\'un participant : core_participant.user_id';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core_participant ADD user_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE core_participant ADD CONSTRAINT fk_core_participant_user FOREIGN KEY (user_id) REFERENCES core_user (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX idx_core_participant_user ON core_participant (user_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core_participant DROP CONSTRAINT fk_core_participant_user');
        $this->addSql('DROP INDEX idx_core_participant_user');
        $this->addSql('ALTER TABLE core_participant DROP user_id');
    }
}
