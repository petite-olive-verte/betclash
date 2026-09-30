<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * La lignée d'une partie relancée (#147, doc/02-base-de-donnees.md §3).
 *
 * `core_event.restarted_from_id` pointe la partie que celle-ci remplace. Elle
 * porte tout le poids de l'adressage de l'archive : la relance lui **prend**
 * son code de partie, pour que téléphones, mur et desk gardent leur adresse,
 * et sans ce lien le code neuf de l'archive n'existerait plus que le temps
 * d'un affichage. La section Direction remonte la chaîne pour le dire au
 * commissaire, à toute profondeur.
 *
 * Avec clé étrangère, contrairement aux accroches du mur : ici la cible est
 * une ligne de `core_event`, donc du même module (doc/01-architecture.md §3.4).
 * `ON DELETE SET NULL` plutôt que `CASCADE` — supprimer une archive ne doit
 * pas emporter la partie vivante qui l'a remplacée.
 *
 * Aucune reprise de données : une partie qui n'est la relance de rien porte
 * exactement `NULL`, et c'est le cas de toutes celles d'avant ce ticket.
 */
final class Version20260930170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'La lignée d\'une partie relancée : core_event.restarted_from_id (#147)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE core_event ADD restarted_from_id UUID DEFAULT NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE core_event
                ADD CONSTRAINT fk_core_event_restarted_from
                FOREIGN KEY (restarted_from_id) REFERENCES core_event (id)
                ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_core_event_restarted_from ON core_event (restarted_from_id)
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE core_event DROP CONSTRAINT fk_core_event_restarted_from
            SQL);
        $this->addSql(<<<'SQL'
            DROP INDEX idx_core_event_restarted_from
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE core_event DROP restarted_from_id
            SQL);
    }
}
