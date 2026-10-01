<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Le rang d'avant le dernier changement, pour que le téléphone dise « ↑1 »
 * sur la ligne épinglée du classement (#189). Vide pour les lignes déjà là :
 * elles n'ont pas encore bougé depuis.
 */
final class Version20261001080000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Le rang précédent du classement individuel : duel_ranking_snapshot.previous_rank';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE duel_ranking_snapshot ADD previous_rank SMALLINT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE duel_ranking_snapshot DROP previous_rank');
    }
}
