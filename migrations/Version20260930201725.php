<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Le compte de l'organisateur (#169) : une adresse, sans mot de passe. Il naît
 * au premier lien magique suivi, et sa date de connexion rend chaque lien à
 * usage unique.
 */
final class Version20260930201725 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Le compte de l\'organisateur : core_user, une adresse unique et sa dernière connexion';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE core_user (id UUID NOT NULL, email VARCHAR(180) NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, last_login_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_core_user_email ON core_user (email)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE core_user');
    }
}
