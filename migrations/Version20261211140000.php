<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Les bulletins du vote du slogan (#280, ADR-061).
 */
final class Version20261211140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Le vote du slogan : team_slogan_vote (#280)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE team_slogan_vote (id UUID NOT NULL, rank SMALLINT NOT NULL, cast_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, event_id UUID NOT NULL, phase_id UUID NOT NULL, voter_id UUID NOT NULL, team_id UUID NOT NULL, PRIMARY KEY (id), CONSTRAINT chk_team_slogan_vote_rank CHECK (rank BETWEEN 1 AND 3))');
        $this->addSql('CREATE INDEX IDX_AB70426371F7E88B ON team_slogan_vote (event_id)');
        $this->addSql('CREATE INDEX IDX_AB70426399091188 ON team_slogan_vote (phase_id)');
        $this->addSql('CREATE INDEX IDX_AB704263EBB4B8AD ON team_slogan_vote (voter_id)');
        $this->addSql('CREATE INDEX IDX_AB704263296CD8AE ON team_slogan_vote (team_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_team_slogan_vote_rank ON team_slogan_vote (phase_id, voter_id, rank)');
        $this->addSql('CREATE UNIQUE INDEX uniq_team_slogan_vote_team ON team_slogan_vote (phase_id, voter_id, team_id)');
        $this->addSql('ALTER TABLE team_slogan_vote ADD CONSTRAINT FK_AB70426371F7E88B FOREIGN KEY (event_id) REFERENCES core_event (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE team_slogan_vote ADD CONSTRAINT FK_AB70426399091188 FOREIGN KEY (phase_id) REFERENCES core_phase (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE team_slogan_vote ADD CONSTRAINT FK_AB704263EBB4B8AD FOREIGN KEY (voter_id) REFERENCES core_participant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE team_slogan_vote ADD CONSTRAINT FK_AB704263296CD8AE FOREIGN KEY (team_id) REFERENCES team_team (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE team_slogan_vote DROP CONSTRAINT FK_AB70426371F7E88B');
        $this->addSql('ALTER TABLE team_slogan_vote DROP CONSTRAINT FK_AB70426399091188');
        $this->addSql('ALTER TABLE team_slogan_vote DROP CONSTRAINT FK_AB704263EBB4B8AD');
        $this->addSql('ALTER TABLE team_slogan_vote DROP CONSTRAINT FK_AB704263296CD8AE');
        $this->addSql('DROP TABLE team_slogan_vote');
    }
}
