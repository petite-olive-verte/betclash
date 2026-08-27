<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Les tours, les duels et les manches (doc/02-base-de-donnees.md §4).
 *
 * Deux choses ne sont **pas** ici, et c'est voulu :
 * - une clé étrangère vers `game_game` : le catalogue est à Games, et on ne
 *   traverse pas une frontière de module par une contrainte
 *   (doc/01-architecture.md §3.4) ;
 * - l'unicité de la paire de joueurs sur l'édition. Le §4 la décrit, mais
 *   l'appariement a le droit de relâcher « jamais deux fois le même
 *   adversaire » quand plus rien ne tient (doc/08-appariement-suisse.md §4) :
 *   un index qui refuserait ce cas ferait échouer la publication au moment où
 *   le commissaire a le moins besoin d'une surprise. La contrainte reste tenue
 *   par l'algorithme, qui la signale quand il la relâche.
 *
 * `participant_b_id`, `game_id` et `table_label` sont nullables pour le bye :
 * le joueur seul d'un effectif impair garde une ligne dans son tour.
 */
final class Version20260827135233 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Tours, duels et manches : duel_round, duel_duel, duel_leg';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE duel_round (id UUID NOT NULL, number SMALLINT NOT NULL, status VARCHAR(16) NOT NULL, published_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, closed_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, event_id UUID NOT NULL, phase_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_ABBB65A371F7E88B ON duel_round (event_id)');
        $this->addSql('CREATE INDEX IDX_ABBB65A399091188 ON duel_round (phase_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_duel_round_numero ON duel_round (phase_id, number)');

        $this->addSql('CREATE TABLE duel_duel (id UUID NOT NULL, game_id UUID DEFAULT NULL, table_label VARCHAR(20) DEFAULT NULL, status VARCHAR(16) NOT NULL, legs_to_win SMALLINT NOT NULL, score_a SMALLINT DEFAULT 0 NOT NULL, score_b SMALLINT DEFAULT 0 NOT NULL, points_a SMALLINT DEFAULT 0 NOT NULL, points_b SMALLINT DEFAULT 0 NOT NULL, relaxations JSON NOT NULL, started_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, settled_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, cancelled_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, cancel_reason TEXT DEFAULT NULL, version INT DEFAULT 1 NOT NULL, event_id UUID NOT NULL, round_id UUID NOT NULL, participant_a_id UUID NOT NULL, participant_b_id UUID DEFAULT NULL, winner_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_A53DD7F571F7E88B ON duel_duel (event_id)');
        $this->addSql('CREATE INDEX IDX_A53DD7F5EF6A4166 ON duel_duel (participant_a_id)');
        $this->addSql('CREATE INDEX IDX_A53DD7F5FDDFEE88 ON duel_duel (participant_b_id)');
        $this->addSql('CREATE INDEX IDX_A53DD7F55DFCD4B8 ON duel_duel (winner_id)');
        $this->addSql('CREATE INDEX idx_duel_duel_round ON duel_duel (round_id)');
        $this->addSql('CREATE INDEX idx_duel_duel_event_status ON duel_duel (event_id, status)');
        // Personne ne se rencontre soi-même : la garde est dans l'entité, et
        // aussi ici — une commande de secours n'a pas d'entité à traverser.
        $this->addSql('ALTER TABLE duel_duel ADD CONSTRAINT chk_duel_duel_adversaires CHECK (participant_b_id IS NULL OR participant_a_id <> participant_b_id)');

        $this->addSql('CREATE TABLE duel_leg (id UUID NOT NULL, number SMALLINT NOT NULL, score_a INT DEFAULT NULL, score_b INT DEFAULT NULL, recorded_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, duel_id UUID NOT NULL, winner_id UUID NOT NULL, recorded_by UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_92D7CCA858875E ON duel_leg (duel_id)');
        $this->addSql('CREATE INDEX IDX_92D7CCA85DFCD4B8 ON duel_leg (winner_id)');
        $this->addSql('CREATE INDEX IDX_92D7CCA882D4278B ON duel_leg (recorded_by)');
        $this->addSql('CREATE UNIQUE INDEX uniq_duel_leg_numero ON duel_leg (duel_id, number)');

        $this->addSql('ALTER TABLE duel_round ADD CONSTRAINT FK_ABBB65A371F7E88B FOREIGN KEY (event_id) REFERENCES core_event (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE duel_round ADD CONSTRAINT FK_ABBB65A399091188 FOREIGN KEY (phase_id) REFERENCES core_phase (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE duel_duel ADD CONSTRAINT FK_A53DD7F571F7E88B FOREIGN KEY (event_id) REFERENCES core_event (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE duel_duel ADD CONSTRAINT FK_A53DD7F5A6005CA0 FOREIGN KEY (round_id) REFERENCES duel_round (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE duel_duel ADD CONSTRAINT FK_A53DD7F5EF6A4166 FOREIGN KEY (participant_a_id) REFERENCES core_participant (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE duel_duel ADD CONSTRAINT FK_A53DD7F5FDDFEE88 FOREIGN KEY (participant_b_id) REFERENCES core_participant (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE duel_duel ADD CONSTRAINT FK_A53DD7F55DFCD4B8 FOREIGN KEY (winner_id) REFERENCES core_participant (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE duel_leg ADD CONSTRAINT FK_92D7CCA858875E FOREIGN KEY (duel_id) REFERENCES duel_duel (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE duel_leg ADD CONSTRAINT FK_92D7CCA85DFCD4B8 FOREIGN KEY (winner_id) REFERENCES core_participant (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE duel_leg ADD CONSTRAINT FK_92D7CCA882D4278B FOREIGN KEY (recorded_by) REFERENCES core_participant (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE duel_leg DROP CONSTRAINT FK_92D7CCA858875E');
        $this->addSql('ALTER TABLE duel_leg DROP CONSTRAINT FK_92D7CCA85DFCD4B8');
        $this->addSql('ALTER TABLE duel_leg DROP CONSTRAINT FK_92D7CCA882D4278B');
        $this->addSql('ALTER TABLE duel_duel DROP CONSTRAINT FK_A53DD7F571F7E88B');
        $this->addSql('ALTER TABLE duel_duel DROP CONSTRAINT FK_A53DD7F5A6005CA0');
        $this->addSql('ALTER TABLE duel_duel DROP CONSTRAINT FK_A53DD7F5EF6A4166');
        $this->addSql('ALTER TABLE duel_duel DROP CONSTRAINT FK_A53DD7F5FDDFEE88');
        $this->addSql('ALTER TABLE duel_duel DROP CONSTRAINT FK_A53DD7F55DFCD4B8');
        $this->addSql('ALTER TABLE duel_round DROP CONSTRAINT FK_ABBB65A371F7E88B');
        $this->addSql('ALTER TABLE duel_round DROP CONSTRAINT FK_ABBB65A399091188');
        $this->addSql('DROP TABLE duel_leg');
        $this->addSql('DROP TABLE duel_duel');
        $this->addSql('DROP TABLE duel_round');
    }
}
