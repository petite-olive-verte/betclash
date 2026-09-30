<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * L'assistant de création (#172) : le lieu de l'évènement, facultatif, et
 * l'étape que l'organisateur a atteinte, pour que « Reprendre » l'y ramène.
 */
final class Version20260930210634 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'L\'assistant de création : core_event.venue et core_event.setup_step';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core_event ADD venue VARCHAR(80) DEFAULT NULL');
        $this->addSql('ALTER TABLE core_event ADD setup_step SMALLINT DEFAULT 1 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core_event DROP venue');
        $this->addSql('ALTER TABLE core_event DROP setup_step');
    }
}
