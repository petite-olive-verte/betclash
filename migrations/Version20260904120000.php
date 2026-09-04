<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Les matchs d'équipe du dimanche (MVP-21, doc/02-base-de-donnees.md §5).
 *
 * `team_match` porte sa **phase** et non un tour : le round robin n'a pas de
 * tours, il a un ordre. `number` est cet ordre de passage, et
 * `uniq_team_match_numero` garantit qu'une phase ne compte pas deux fois le
 * même — c'est aussi ce qui rend la génération rejouable sans doublon.
 *
 * Deux colonnes du §5 ne sont pas créées, et pour les raisons qui avaient déjà
 * fait refuser `team_team.color` à MVP-20 — rien ne les remplirait :
 *
 * - `table_label` : le §5 n'en donne pas au match, et il ne s'en joue qu'un à
 *   la fois ; la liste du greffier range par `number`.
 * - `best_player_id` : elle ne sert que le marché annexe `best_player`, et
 *   doc/13-tickets.md §1 coupe les paris annexes. La garde de
 *   doc/03-flow-partie.md §6 (« saisi avant le règlement ») n'a donc plus de
 *   marché à servir.
 *
 * Pas de `points_a` / `points_b` non plus, contrairement à `duel_duel` : le §5
 * ne leur donne pas de colonne, et le classement par équipe se recalcule
 * entier depuis les scores et le barème `teams.points` de l'édition.
 *
 * `team_match_leg` est `duel_leg` avec `match_id`, comme le §5 le demande, à
 * une différence près : la manche est gagnée par une **équipe**, pas par un
 * joueur.
 */
final class Version20260904120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Matchs d\'équipe et leurs manches (MVP-21)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE team_match (
                id UUID NOT NULL,
                event_id UUID NOT NULL,
                phase_id UUID NOT NULL,
                number SMALLINT NOT NULL,
                team_a_id UUID NOT NULL,
                team_b_id UUID NOT NULL,
                game_id UUID NOT NULL,
                status VARCHAR(16) NOT NULL,
                legs_to_win SMALLINT NOT NULL,
                winner_team_id UUID DEFAULT NULL,
                score_a SMALLINT DEFAULT 0 NOT NULL,
                score_b SMALLINT DEFAULT 0 NOT NULL,
                started_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                settled_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                cancelled_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                cancel_reason TEXT DEFAULT NULL,
                version INT DEFAULT 1 NOT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX IDX_BD5D8C4571F7E88B ON team_match (event_id)');
        $this->addSql('CREATE INDEX IDX_BD5D8C4599091188 ON team_match (phase_id)');
        $this->addSql('CREATE INDEX IDX_BD5D8C45EA3FA723 ON team_match (team_a_id)');
        $this->addSql('CREATE INDEX IDX_BD5D8C45F88A08CD ON team_match (team_b_id)');
        $this->addSql('CREATE INDEX IDX_BD5D8C45C5237001 ON team_match (winner_team_id)');
        $this->addSql('CREATE INDEX idx_team_match_event_status ON team_match (event_id, status)');
        $this->addSql('CREATE UNIQUE INDEX uniq_team_match_numero ON team_match (phase_id, number)');

        $this->addSql(<<<'SQL'
            CREATE TABLE team_match_leg (
                id UUID NOT NULL,
                match_id UUID NOT NULL,
                number SMALLINT NOT NULL,
                winner_team_id UUID NOT NULL,
                recorded_by UUID DEFAULT NULL,
                recorded_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX IDX_C69B3F762ABEACD6 ON team_match_leg (match_id)');
        $this->addSql('CREATE INDEX IDX_C69B3F76C5237001 ON team_match_leg (winner_team_id)');
        $this->addSql('CREATE INDEX IDX_C69B3F7682D4278B ON team_match_leg (recorded_by)');
        $this->addSql('CREATE UNIQUE INDEX uniq_team_match_leg_numero ON team_match_leg (match_id, number)');

        $this->addSql('ALTER TABLE team_match ADD CONSTRAINT FK_BD5D8C4571F7E88B FOREIGN KEY (event_id) REFERENCES core_event (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE team_match ADD CONSTRAINT FK_BD5D8C4599091188 FOREIGN KEY (phase_id) REFERENCES core_phase (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE team_match ADD CONSTRAINT FK_BD5D8C45EA3FA723 FOREIGN KEY (team_a_id) REFERENCES team_team (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE team_match ADD CONSTRAINT FK_BD5D8C45F88A08CD FOREIGN KEY (team_b_id) REFERENCES team_team (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE team_match ADD CONSTRAINT FK_BD5D8C45C5237001 FOREIGN KEY (winner_team_id) REFERENCES team_team (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE team_match_leg ADD CONSTRAINT FK_C69B3F762ABEACD6 FOREIGN KEY (match_id) REFERENCES team_match (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE team_match_leg ADD CONSTRAINT FK_C69B3F76C5237001 FOREIGN KEY (winner_team_id) REFERENCES team_team (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE team_match_leg ADD CONSTRAINT FK_C69B3F7682D4278B FOREIGN KEY (recorded_by) REFERENCES core_participant (id) ON DELETE SET NULL NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE team_match_leg DROP CONSTRAINT FK_C69B3F762ABEACD6');
        $this->addSql('ALTER TABLE team_match_leg DROP CONSTRAINT FK_C69B3F76C5237001');
        $this->addSql('ALTER TABLE team_match_leg DROP CONSTRAINT FK_C69B3F7682D4278B');
        $this->addSql('ALTER TABLE team_match DROP CONSTRAINT FK_BD5D8C4571F7E88B');
        $this->addSql('ALTER TABLE team_match DROP CONSTRAINT FK_BD5D8C4599091188');
        $this->addSql('ALTER TABLE team_match DROP CONSTRAINT FK_BD5D8C45EA3FA723');
        $this->addSql('ALTER TABLE team_match DROP CONSTRAINT FK_BD5D8C45F88A08CD');
        $this->addSql('ALTER TABLE team_match DROP CONSTRAINT FK_BD5D8C45C5237001');
        $this->addSql('DROP TABLE team_match_leg');
        $this->addSql('DROP TABLE team_match');
    }
}
