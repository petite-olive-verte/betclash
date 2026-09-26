<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Les titres de la remise des prix (MVP-24, doc/02-base-de-donnees.md §titre).
 *
 * Une ligne par distinction et par édition, d'où l'unique sur `(event_id,
 * key)` : c'est la base qui interdit qu'une cérémonie rejouée pose cinq titres
 * de plus, et non le service.
 *
 * Pas de colonne `rule` : le §titre en prévoit une en jsonb pour la v1, mais
 * les cinq règles sont câblées dans `Titles\Domain\TitleKey` et aucune
 * interface ne les édite. Une colonne qu'on ne peut ni lire ni écrire depuis
 * l'application est une colonne qui se désaccorde du code.
 *
 * `standings` est un tableau de lignes déjà aplaties — rang, nom, détail,
 * identifiant de participant ou d'équipe. Il est **figé** au calcul : le
 * classement décerné doit rester celui de l'instant où il l'a été, même si un
 * score se corrige après coup.
 *
 * Les deux colonnes de vainqueur sont nullables, et pour trois raisons
 * distinctes : quatre titres couronnent un participant, l'équipe championne
 * couronne une équipe, et un titre que personne n'a mérité n'en a aucun.
 * `winner_team_id` n'a pas de clé étrangère — l'équipe vit dans un autre
 * module, qui ne se référence que par identifiant (doc/01-architecture.md
 * §3.4).
 */
final class Version20260905120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Titres de la remise des prix (MVP-24)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE title_title (
                id UUID NOT NULL,
                event_id UUID NOT NULL,
                key VARCHAR(32) NOT NULL,
                label VARCHAR(60) NOT NULL,
                position SMALLINT NOT NULL,
                status VARCHAR(16) NOT NULL,
                winner_participant_id UUID DEFAULT NULL,
                winner_team_id UUID DEFAULT NULL,
                standings JSONB NOT NULL,
                computed_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                revealed_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                PRIMARY KEY(id)
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_title_title_cle ON title_title (event_id, key)
            SQL);

        $this->addSql(<<<'SQL'
            CREATE INDEX idx_title_title_position ON title_title (event_id, position)
            SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE title_title
                ADD CONSTRAINT fk_title_title_event
                FOREIGN KEY (event_id) REFERENCES core_event (id) ON DELETE CASCADE
            SQL);

        // Le vainqueur s'efface si le participant disparaît, mais le titre
        // reste : une cérémonie tenue ne se dédit pas parce qu'une ligne a été
        // purgée.
        $this->addSql(<<<'SQL'
            ALTER TABLE title_title
                ADD CONSTRAINT fk_title_title_winner
                FOREIGN KEY (winner_participant_id) REFERENCES core_participant (id) ON DELETE SET NULL
            SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE title_title
                ADD CONSTRAINT chk_title_title_statut
                CHECK (status IN ('pending', 'computed', 'revealed'))
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE title_title');
    }
}
