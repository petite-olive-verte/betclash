<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Le retardataire demande à jouer, le greffier valide (#264). La colonne est
 * nullable : vide, personne n'attend — c'est l'état de tous les participants
 * déjà entrés.
 */
final class Version20261010150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Demande pour jouer : core_participant.play_requested_at';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core_participant ADD play_requested_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core_participant DROP play_requested_at');
    }
}
