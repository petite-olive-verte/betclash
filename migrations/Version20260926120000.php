<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Un tour = un jeu (MVP-13b, #99, doc/02-base-de-donnees.md §4).
 *
 * Le jeu quitte le duel pour le **tour** : `duel_round.game_id` dit à quoi tout
 * le monde joue, et c'est elle qui rend un jeu consommé — le desk ne propose
 * que ceux qu'aucun tour ne porte. Le duel garde son `game_id`, copié du tour,
 * parce que les marchés et les écrans le lisent là.
 *
 * `duel_duel.table_label` (« Terrain 3 ») laisse la place à `position`, le rang
 * du duel dans la file : les duels d'un tour s'enchaînent sur le terrain du
 * jeu, ils ne se jouent plus en même temps. Elle est nullable, pour l'exempt,
 * qui ne passe pas.
 *
 * `game_game.tables` disparaît : la capacité par jeu n'a plus de lecteur, et la
 * laisser inviterait à ressusciter une contrainte que ce ticket retire de
 * l'appariement.
 *
 * Le remplissage des deux colonnes tient les tours déjà publiés en local : le
 * jeu du tour est celui de son premier duel — sous l'ancien modèle, un tour en
 * portait plusieurs, donc c'est un choix, pas une vérité — et la position suit
 * l'ordre de création des duels, celui de la grille.
 *
 * Deux énoncés peuvent **échouer** sur des données anciennes, et c'est voulu :
 * le `SET NOT NULL` si un tour n'a aucun duel dont tirer un jeu, et l'unique si
 * deux tours retombent sur le même — l'ancien modèle ne l'interdisait que par
 * paire de joueurs. Mieux vaut qu'un humain regarde que d'inventer un jeu.
 */
final class Version20260926120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Le jeu passe du duel au tour, le terrain devient un ordre de passage (MVP-13b)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE duel_round ADD game_id UUID DEFAULT NULL
            SQL);

        $this->addSql(<<<'SQL'
            UPDATE duel_round SET game_id = (
                SELECT d.game_id FROM duel_duel d
                WHERE d.round_id = duel_round.id AND d.game_id IS NOT NULL
                ORDER BY d.id
                LIMIT 1
            )
            SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE duel_round ALTER game_id SET NOT NULL
            SQL);

        // Un jeu ne se joue qu'une fois : la garde de lecture d'`UnplayedGames`
        // donne le message, l'unique tient la course de deux publications.
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_duel_round_jeu ON duel_round (event_id, game_id)
            SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE duel_duel ADD position SMALLINT DEFAULT NULL
            SQL);

        $this->addSql(<<<'SQL'
            UPDATE duel_duel SET position = file.rang
            FROM (
                SELECT id, ROW_NUMBER() OVER (PARTITION BY round_id ORDER BY id) AS rang
                FROM duel_duel
                WHERE participant_b_id IS NOT NULL
            ) AS file
            WHERE duel_duel.id = file.id
            SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE duel_duel DROP table_label
            SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE game_game DROP tables
            SQL);
    }

    public function down(Schema $schema): void
    {
        // Le libellé de terrain se reconstruit depuis la position, et la
        // capacité repart à un terrain par jeu : c'était sa valeur par défaut.
        $this->addSql(<<<'SQL'
            ALTER TABLE game_game ADD tables SMALLINT DEFAULT 1 NOT NULL
            SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE duel_duel ADD table_label VARCHAR(20) DEFAULT NULL
            SQL);

        $this->addSql(<<<'SQL'
            UPDATE duel_duel SET table_label = 'Terrain ' || position WHERE position IS NOT NULL
            SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE duel_duel DROP position
            SQL);

        $this->addSql(<<<'SQL'
            DROP INDEX uniq_duel_round_jeu
            SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE duel_round DROP game_id
            SQL);
    }
}
