<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Le code de reprise à 4 chiffres revient (#192, ADR-044), haché sur le
 * participant. Vide pour qui est déjà entré : ses paramètres lui en tirent un.
 */
final class Version20261001100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Le code de reprise : core_participant.recovery_code_hash';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core_participant ADD recovery_code_hash VARCHAR(72) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core_participant DROP recovery_code_hash');
    }
}
