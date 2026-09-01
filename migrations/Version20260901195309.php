<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Le cache de lecture du classement individuel (MVP-15,
 * doc/02-base-de-donnees.md §4).
 *
 * Pas de colonne `id` : la clé primaire est la paire `(event_id,
 * participant_id)`. Un joueur n'a qu'une ligne par édition, et c'est la base
 * qui le garantit — le recalcul réécrit, il n'empile pas.
 *
 * `buchholz` est un entier, là où le §4 le note `numeric` : c'est une somme
 * des points de ses adversaires, et les points sont entiers. On ne réserve pas
 * une décimale que rien ne produit.
 *
 * `rank` n'est pas un mot réservé de PostgreSQL — c'est un nom de fonction de
 * fenêtrage, pas un mot-clé — donc la colonne garde le nom du §4.
 */
final class Version20260901195309 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Classement individuel : duel_ranking_snapshot';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE duel_ranking_snapshot (event_id UUID NOT NULL, participant_id UUID NOT NULL, rank SMALLINT NOT NULL, points INT NOT NULL, wins SMALLINT NOT NULL, losses SMALLINT NOT NULL, legs_for SMALLINT NOT NULL, legs_against SMALLINT NOT NULL, buchholz INT NOT NULL, computed_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, PRIMARY KEY (event_id, participant_id))');
        $this->addSql('CREATE INDEX IDX_9BA44CCE71F7E88B ON duel_ranking_snapshot (event_id)');
        $this->addSql('CREATE INDEX IDX_9BA44CCE9D1C3019 ON duel_ranking_snapshot (participant_id)');
        // L'écran maître lit le classement dans l'ordre, et rien d'autre.
        $this->addSql('CREATE INDEX idx_duel_ranking_snapshot_rang ON duel_ranking_snapshot (event_id, rank)');

        $this->addSql('ALTER TABLE duel_ranking_snapshot ADD CONSTRAINT FK_9BA44CCE71F7E88B FOREIGN KEY (event_id) REFERENCES core_event (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE duel_ranking_snapshot ADD CONSTRAINT FK_9BA44CCE9D1C3019 FOREIGN KEY (participant_id) REFERENCES core_participant (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE duel_ranking_snapshot');
    }
}
