<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Le mot de passe commissaire se règle dans la partie (#246). La colonne est
 * nullable : une partie qui n'en a pas s'ouvre avec celui du serveur, comme
 * avant. La session retient si elle a pris le desk par mot de passe, pour
 * le lui retirer quand il change ; les desks déjà ouverts sont réputés
 * ouverts autrement, faute de pouvoir le savoir.
 */
final class Version20261005100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Mot de passe commissaire par partie : core_event.staff_password, core_session.staff_by_password';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core_event ADD staff_password VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE core_session ADD staff_by_password BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core_session DROP staff_by_password');
        $this->addSql('ALTER TABLE core_event DROP staff_password');
    }
}
