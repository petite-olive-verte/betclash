<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * L'équipe d'organisation d'une partie (#174, ADR-041) : les invitations par
 * e-mail, leur rôle, leur compte une fois acceptées. Une adresse n'a qu'une
 * invitation vivante par partie.
 */
final class Version20260930213010 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'L\'équipe d\'organisation : core_event_staff, invitations par e-mail et rôles';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE core_event_staff (id UUID NOT NULL, email VARCHAR(180) NOT NULL, role VARCHAR(16) NOT NULL, invited_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, accepted_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, revoked_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, event_id UUID NOT NULL, user_id UUID DEFAULT NULL, invited_by_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_core_event_staff_user ON core_event_staff (user_id)');
        $this->addSql('CREATE INDEX idx_core_event_staff_invited_by ON core_event_staff (invited_by_id)');
        $this->addSql('CREATE INDEX idx_core_event_staff_event ON core_event_staff (event_id)');
        $this->addSql('CREATE INDEX idx_core_event_staff_email ON core_event_staff (email)');
        $this->addSql('CREATE UNIQUE INDEX uniq_core_event_staff_active ON core_event_staff (event_id, email) WHERE (revoked_at IS NULL)');
        $this->addSql('ALTER TABLE core_event_staff ADD CONSTRAINT fk_core_event_staff_event FOREIGN KEY (event_id) REFERENCES core_event (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE core_event_staff ADD CONSTRAINT fk_core_event_staff_user FOREIGN KEY (user_id) REFERENCES core_user (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE core_event_staff ADD CONSTRAINT fk_core_event_staff_invited_by FOREIGN KEY (invited_by_id) REFERENCES core_user (id) ON DELETE SET NULL NOT DEFERRABLE');
        // L'invitation qui a ouvert le desk d'une session : son retrait la
        // rétrograde (#174).
        $this->addSql('ALTER TABLE core_session ADD staff_member_id UUID DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core_event_staff DROP CONSTRAINT fk_core_event_staff_event');
        $this->addSql('ALTER TABLE core_event_staff DROP CONSTRAINT fk_core_event_staff_user');
        $this->addSql('ALTER TABLE core_event_staff DROP CONSTRAINT fk_core_event_staff_invited_by');
        $this->addSql('ALTER TABLE core_session DROP staff_member_id');
        $this->addSql('DROP TABLE core_event_staff');
    }
}
