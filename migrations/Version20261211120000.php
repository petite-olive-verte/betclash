<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * La bataille : toutes les équipes dans une seule partie, sur un jeu au
 * dernier survivant (#278, ADR-059).
 */
final class Version20261211120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les batailles au dernier survivant : team_battle (#278)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE team_battle (id UUID NOT NULL, game_id UUID NOT NULL, status VARCHAR(16) NOT NULL, settled_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, cancelled_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, cancel_reason TEXT DEFAULT NULL, version INT DEFAULT 1 NOT NULL, event_id UUID NOT NULL, phase_id UUID NOT NULL, round_id UUID NOT NULL, survivor_id UUID DEFAULT NULL, winner_team_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_658250ED71F7E88B ON team_battle (event_id)');
        $this->addSql('CREATE INDEX IDX_658250ED99091188 ON team_battle (phase_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_658250EDA6005CA0 ON team_battle (round_id)');
        $this->addSql('CREATE INDEX IDX_658250ED284CCBC5 ON team_battle (survivor_id)');
        $this->addSql('CREATE INDEX IDX_658250EDC5237001 ON team_battle (winner_team_id)');
        $this->addSql('CREATE INDEX idx_team_battle_event_status ON team_battle (event_id, status)');
        $this->addSql('ALTER TABLE team_battle ADD CONSTRAINT FK_658250ED71F7E88B FOREIGN KEY (event_id) REFERENCES core_event (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE team_battle ADD CONSTRAINT FK_658250ED99091188 FOREIGN KEY (phase_id) REFERENCES core_phase (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE team_battle ADD CONSTRAINT FK_658250EDA6005CA0 FOREIGN KEY (round_id) REFERENCES team_round (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE team_battle ADD CONSTRAINT FK_658250ED284CCBC5 FOREIGN KEY (survivor_id) REFERENCES core_participant (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE team_battle ADD CONSTRAINT FK_658250EDC5237001 FOREIGN KEY (winner_team_id) REFERENCES team_team (id) ON DELETE SET NULL NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE team_battle DROP CONSTRAINT FK_658250ED71F7E88B');
        $this->addSql('ALTER TABLE team_battle DROP CONSTRAINT FK_658250ED99091188');
        $this->addSql('ALTER TABLE team_battle DROP CONSTRAINT FK_658250EDA6005CA0');
        $this->addSql('ALTER TABLE team_battle DROP CONSTRAINT FK_658250ED284CCBC5');
        $this->addSql('ALTER TABLE team_battle DROP CONSTRAINT FK_658250EDC5237001');
        $this->addSql('DROP TABLE team_battle');
    }
}
