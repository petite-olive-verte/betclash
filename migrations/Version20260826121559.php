<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ce qu'il faut pour entrer dans la partie : la clé d'unicité du pseudo — sans
 * casse ni accents — et le drapeau staff d'une session
 * (doc/05-flow-invitation.md §3, doc/13-tickets.md §1).
 *
 * Les colonnes arrivent avec une valeur par défaut, puis la perdent : une base
 * de démonstration déjà peuplée passe la migration sans broncher.
 */
final class Version20260826121559 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Entrée par code : core_participant.nickname_key et core_session.staff';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE core_participant ADD nickname_key VARCHAR(32) DEFAULT '' NOT NULL");
        $this->addSql('UPDATE core_participant SET nickname_key = LOWER(nickname)');
        $this->addSql('ALTER TABLE core_participant ALTER nickname_key DROP DEFAULT');
        $this->addSql('CREATE UNIQUE INDEX uniq_core_participant_nickname_key ON core_participant (event_id, nickname_key)');
        $this->addSql('ALTER TABLE core_session ADD staff BOOLEAN DEFAULT FALSE NOT NULL');
        $this->addSql('ALTER TABLE core_session ALTER staff DROP DEFAULT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX uniq_core_participant_nickname_key');
        $this->addSql('ALTER TABLE core_participant DROP nickname_key');
        $this->addSql('ALTER TABLE core_session DROP staff');
    }
}
