<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Une partie a un organisateur (#170, doc/02-base-de-donnees.md §3). Les
 * parties déjà en base n'en ont pas : `betclash:event:owner` les rattache.
 */
final class Version20260930204911 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Le propriétaire d\'une partie : core_event.owner_user_id, nullable, vers core_user';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core_event ADD owner_user_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE core_event ADD CONSTRAINT fk_core_event_owner FOREIGN KEY (owner_user_id) REFERENCES core_user (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX idx_core_event_owner ON core_event (owner_user_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core_event DROP CONSTRAINT fk_core_event_owner');
        $this->addSql('DROP INDEX idx_core_event_owner');
        $this->addSql('ALTER TABLE core_event DROP owner_user_id');
    }
}
