<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Le socle : évènement, programme, participants, sessions anonymes, catalogue
 * de jeux (doc/02-base-de-donnees.md §3 et §7).
 *
 * Les énumérations sont des VARCHAR contraints côté PHP plutôt que des types
 * ENUM PostgreSQL : ajouter un état ne demande alors pas de migration de type.
 */
final class Version20260826114554 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Entités du socle : core_event, core_phase, core_participant, core_session, game_game';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE core_event (id UUID NOT NULL, name VARCHAR(80) NOT NULL, edition VARCHAR(40) NOT NULL, slug VARCHAR(80) NOT NULL, join_code VARCHAR(6) NOT NULL, status VARCHAR(16) NOT NULL, starts_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, ends_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, timezone VARCHAR(40) NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_core_event_slug ON core_event (slug)');
        $this->addSql('CREATE UNIQUE INDEX uniq_core_event_join_code ON core_event (join_code)');
        $this->addSql('CREATE TABLE core_participant (id UUID NOT NULL, nickname VARCHAR(24) NOT NULL, avatar VARCHAR(32) NOT NULL, role VARCHAR(16) NOT NULL, status VARCHAR(16) NOT NULL, joined_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, last_seen_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, event_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_AEF57B71F7E88B ON core_participant (event_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_core_participant_nickname ON core_participant (event_id, nickname)');
        $this->addSql('CREATE TABLE core_phase (id UUID NOT NULL, position SMALLINT NOT NULL, kind VARCHAR(16) NOT NULL, label VARCHAR(60) NOT NULL, status VARCHAR(16) NOT NULL, starts_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, settings JSON NOT NULL, event_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_E73CF72B71F7E88B ON core_phase (event_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_core_phase_position ON core_phase (event_id, position)');
        $this->addSql('CREATE TABLE core_session (id UUID NOT NULL, token_hash VARCHAR(64) NOT NULL, user_agent_hint VARCHAR(120) DEFAULT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, last_used_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, revoked_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, participant_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_C25360E79D1C3019 ON core_session (participant_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_core_session_token ON core_session (token_hash)');
        $this->addSql('CREATE TABLE game_game (id UUID NOT NULL, name VARCHAR(60) NOT NULL, material TEXT NOT NULL, rules TEXT NOT NULL, win_condition TEXT NOT NULL, format VARCHAR(8) NOT NULL, leg_duration_min SMALLINT NOT NULL, tables SMALLINT DEFAULT 1 NOT NULL, status VARCHAR(16) NOT NULL, reviewed_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, event_id UUID NOT NULL, proposed_by UUID DEFAULT NULL, sponsor_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_C83E5DA071F7E88B ON game_game (event_id)');
        $this->addSql('CREATE INDEX IDX_C83E5DA044BF1B65 ON game_game (proposed_by)');
        $this->addSql('CREATE INDEX IDX_C83E5DA012F7FB51 ON game_game (sponsor_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_game_game_name ON game_game (event_id, name)');
        $this->addSql('ALTER TABLE core_participant ADD CONSTRAINT FK_AEF57B71F7E88B FOREIGN KEY (event_id) REFERENCES core_event (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE core_phase ADD CONSTRAINT FK_E73CF72B71F7E88B FOREIGN KEY (event_id) REFERENCES core_event (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE core_session ADD CONSTRAINT FK_C25360E79D1C3019 FOREIGN KEY (participant_id) REFERENCES core_participant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE game_game ADD CONSTRAINT FK_C83E5DA071F7E88B FOREIGN KEY (event_id) REFERENCES core_event (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE game_game ADD CONSTRAINT FK_C83E5DA044BF1B65 FOREIGN KEY (proposed_by) REFERENCES core_participant (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE game_game ADD CONSTRAINT FK_C83E5DA012F7FB51 FOREIGN KEY (sponsor_id) REFERENCES core_participant (id) ON DELETE SET NULL NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core_participant DROP CONSTRAINT FK_AEF57B71F7E88B');
        $this->addSql('ALTER TABLE core_phase DROP CONSTRAINT FK_E73CF72B71F7E88B');
        $this->addSql('ALTER TABLE core_session DROP CONSTRAINT FK_C25360E79D1C3019');
        $this->addSql('ALTER TABLE game_game DROP CONSTRAINT FK_C83E5DA071F7E88B');
        $this->addSql('ALTER TABLE game_game DROP CONSTRAINT FK_C83E5DA044BF1B65');
        $this->addSql('ALTER TABLE game_game DROP CONSTRAINT FK_C83E5DA012F7FB51');
        $this->addSql('DROP TABLE core_event');
        $this->addSql('DROP TABLE core_participant');
        $this->addSql('DROP TABLE core_phase');
        $this->addSql('DROP TABLE core_session');
        $this->addSql('DROP TABLE game_game');
    }
}
