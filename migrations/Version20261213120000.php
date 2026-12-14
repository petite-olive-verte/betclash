<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Le mode d'une partie (#298) : l'Olympiade, ou les Jeux de Noël Lyve. Les
 * parties d'avant n'avaient que l'Olympiade, y compris les répétitions de
 * Noël montées avant ce mode : elles en gardent les mots dans l'assistant.
 */
final class Version20261213120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Le mode de partie : core_event.mode (#298)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE core_event ADD mode VARCHAR(20) DEFAULT 'olympiade' NOT NULL");
        $this->addSql('ALTER TABLE core_event ALTER mode DROP DEFAULT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core_event DROP mode');
    }
}
