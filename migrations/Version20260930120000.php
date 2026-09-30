<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Le dimanche se tient comme le samedi (#148, doc/02-base-de-donnees.md §5).
 *
 * `team_round` est le tour d'équipes : un jeu, et les matchs qui s'y
 * enchaînent. Il a la forme de `duel_round`, et ses deux uniques tiennent les
 * deux mêmes courses : deux publications qui calculent le même numéro, et un
 * jeu joué deux fois. Le second est **par format** : `duel_round` a le sien,
 * donc un jeu « les deux » joué en duel le samedi reste jouable en équipe.
 *
 * `team_match.round_id` naît **nullable** : les matchs du round robin d'avant,
 * que l'activation de la phase posait d'un bloc, n'ont pas de tour. Ils
 * restent en base, lisibles et jouables à leur `legs_to_win` copié.
 *
 * `team_match.relaxations` naît avec son défaut, une liste vide. Il sert les
 * lignes déjà là, et reste : le mapping le porte, comme la colonne du samedi.
 *
 * Rien n'est touché au livre de comptes (ADR-003).
 */
final class Version20260930120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les tours d\'équipes : team_round, et le tour et les relaxations de chaque match (#148)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE team_round (
                id UUID NOT NULL,
                number SMALLINT NOT NULL,
                game_id UUID NOT NULL,
                published_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                event_id UUID NOT NULL,
                phase_id UUID NOT NULL,
                PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('CREATE INDEX IDX_2E8A37471F7E88B ON team_round (event_id)');
        $this->addSql('CREATE INDEX IDX_2E8A37499091188 ON team_round (phase_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_team_round_number ON team_round (phase_id, number)');
        $this->addSql('CREATE UNIQUE INDEX uniq_team_round_game ON team_round (event_id, game_id)');
        $this->addSql('ALTER TABLE team_round ADD CONSTRAINT FK_2E8A37471F7E88B FOREIGN KEY (event_id) REFERENCES core_event (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE team_round ADD CONSTRAINT FK_2E8A37499091188 FOREIGN KEY (phase_id) REFERENCES core_phase (id) ON DELETE CASCADE NOT DEFERRABLE');

        $this->addSql("ALTER TABLE team_match ADD relaxations JSON DEFAULT '[]' NOT NULL");
        $this->addSql('ALTER TABLE team_match ADD round_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE team_match ADD CONSTRAINT FK_BD5D8C45A6005CA0 FOREIGN KEY (round_id) REFERENCES team_round (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_BD5D8C45A6005CA0 ON team_match (round_id)');
    }

    public function down(Schema $schema): void
    {
        // Les matchs nés d'un tour perdent leur tour, pas leur ligne : ils
        // restent des matchs de la phase, comme ceux du round robin d'avant.
        $this->addSql('ALTER TABLE team_match DROP CONSTRAINT FK_BD5D8C45A6005CA0');
        $this->addSql('DROP INDEX IDX_BD5D8C45A6005CA0');
        $this->addSql('ALTER TABLE team_match DROP round_id');
        $this->addSql('ALTER TABLE team_match DROP relaxations');
        $this->addSql('DROP TABLE team_round');
    }
}
