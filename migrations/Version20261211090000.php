<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Une équipe peut naître sans capitaine, nommée par ses joueurs (#283).
 */
final class Version20261211090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Équipes nommées : le capitaine devient facultatif (#283)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE team_team ALTER captain_id DROP NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE team_team ALTER captain_id SET NOT NULL');
    }
}
