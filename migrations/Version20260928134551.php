<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Les sanctions du commissaire (MVP-26, #27, doc/02-base-de-donnees.md
 * « admin_penalty »).
 *
 * Deux énoncés, et un seul sujet : où vit le −3 d'un match arrangé.
 *
 * `admin_penalty` porte la sanction elle-même — points, jetons facultatifs,
 * motif, duel lié, signataire. Rien ne la réécrit : une sanction levée serait
 * une seconde ligne, de signe contraire.
 *
 * `duel_ranking_snapshot.penalty` porte le nombre **déjà déduit** des points,
 * pour que l'écran affiche « 4 (−3) ». Fondue dans les points, la sanction
 * serait un trou inexpliqué dans le classement, quand doc/12-glossaire.md la
 * veut publique. La colonne naît avec un défaut à zéro : la migration passe
 * sur une base pleine, en plein week-end, sans réécrire une ligne de cache.
 *
 * Aucune nature du livre de comptes n'est touchée : `bet_ledger_entry.kind`
 * est un `VARCHAR(32)`, et les deux reprises de MVP-26 n'y demandent rien.
 */
final class Version20260928134551 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Pénalités du commissaire : admin_penalty, et la colonne qui les rend visibles au classement';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE admin_penalty (
                id UUID NOT NULL,
                event_id UUID NOT NULL,
                participant_id UUID NOT NULL,
                points SMALLINT NOT NULL,
                tokens INT NOT NULL,
                reason TEXT NOT NULL,
                related_duel_id UUID DEFAULT NULL,
                applied_by UUID NOT NULL,
                applied_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('CREATE INDEX IDX_6BDE0D5171F7E88B ON admin_penalty (event_id)');
        $this->addSql('CREATE INDEX IDX_6BDE0D519D1C3019 ON admin_penalty (participant_id)');
        $this->addSql('CREATE INDEX IDX_6BDE0D511ED51C27 ON admin_penalty (applied_by)');
        $this->addSql('CREATE INDEX idx_admin_penalty_participant ON admin_penalty (event_id, participant_id)');
        $this->addSql('ALTER TABLE admin_penalty ADD CONSTRAINT FK_6BDE0D5171F7E88B FOREIGN KEY (event_id) REFERENCES core_event (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE admin_penalty ADD CONSTRAINT FK_6BDE0D519D1C3019 FOREIGN KEY (participant_id) REFERENCES core_participant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE admin_penalty ADD CONSTRAINT FK_6BDE0D511ED51C27 FOREIGN KEY (applied_by) REFERENCES core_participant (id) ON DELETE CASCADE NOT DEFERRABLE');

        // Le défaut sert **le temps de l'ALTER**, pour les lignes déjà là, puis
        // s'en va : c'est Doctrine qui écrit la valeur, et un défaut qui reste
        // en base serait une seconde source de vérité pour la même colonne.
        $this->addSql('ALTER TABLE duel_ranking_snapshot ADD penalty SMALLINT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE duel_ranking_snapshot ALTER penalty DROP DEFAULT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE duel_ranking_snapshot DROP penalty');
        $this->addSql('DROP TABLE admin_penalty');
    }
}
