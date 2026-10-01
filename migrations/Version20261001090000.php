<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * « Je suis là » (#185) : quand chaque camp d'un duel s'est signalé à sa
 * table, pour que le greffier sache qui appeler.
 */
final class Version20261001090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'La présence des deux camps d\'un duel : duel_duel.ready_a_at, ready_b_at';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE duel_duel ADD ready_a_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE duel_duel ADD ready_b_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE duel_duel DROP ready_a_at');
        $this->addSql('ALTER TABLE duel_duel DROP ready_b_at');
    }
}
