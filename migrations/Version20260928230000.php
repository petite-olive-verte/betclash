<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Un jeu ne porte qu'un tour (MVP-13d, #133, doc/02-base-de-donnees.md §4).
 *
 * `uniq_duel_round_jeu (event_id, game_id)` revient, là où #123 l'avait fait
 * sauter pour laisser plusieurs tours sur un jeu. La règle, elle, vit dans
 * `Duels\Service\UnplayedGames`, qui la dit au commissaire avec ses mots ;
 * l'index est le filet, pour les deux publications que la lecture ne sépare pas.
 *
 * La migration **s'arrête** si la base porte déjà un jeu à deux tours — une
 * partie de test jouée sous #123. C'est la doctrine que le `down()` de
 * `Version20260927170000` a posée en retirant cet index : « mieux vaut que
 * l'index refuse de se créer qu'un humain découvre la perte plus tard ». Elle ne
 * nettoie pas d'elle-même, et ce n'est pas un oubli : supprimer une partie
 * cascade jusqu'à `bet_ledger_entry`, dont le trigger refuse tout `DELETE`
 * (ADR-003), et supprimer les seuls tours en trop laisserait des `bet_market`
 * pointant un `subject_id` disparu — la table n'a pas de clé étrangère vers le
 * duel. Le geste qui débloque est un `DELETE` de console sur les tours de test,
 * et le message le nomme.
 */
final class Version20260928230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Un jeu ne porte qu\'un tour : l\'unique (event_id, game_id) revient (MVP-13d)';
    }

    public function up(Schema $schema): void
    {
        $duplicates = (int) $this->connection->fetchOne(<<<'SQL'
            SELECT COUNT(*) FROM (
                SELECT event_id, game_id FROM duel_round GROUP BY event_id, game_id HAVING COUNT(*) > 1
            ) AS doublons
            SQL);

        $this->abortIf(
            $duplicates > 0,
            \sprintf(
                '%d jeu%s porte%s plusieurs tours, hérité%s de #123 : l\'unique ne peut pas se créer. '
                .'Supprime les tours en trop (SELECT event_id, game_id FROM duel_round GROUP BY 1, 2 HAVING COUNT(*) > 1) '
                .'avant de rejouer cette migration.',
                $duplicates,
                $duplicates > 1 ? 'x' : '',
                $duplicates > 1 ? 'nt' : '',
                $duplicates > 1 ? 's' : '',
            ),
        );

        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_duel_round_jeu ON duel_round (event_id, game_id)
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            DROP INDEX uniq_duel_round_jeu
            SQL);
    }
}
