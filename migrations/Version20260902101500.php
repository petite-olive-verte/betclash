<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ce que le vidéoprojecteur montre, porté par la partie (MVP-18,
 * doc/07-temps-reel.md §6).
 *
 * Deux colonnes sur `core_event`, et non une table à part : il n'y a qu'un
 * mur par édition, et un réglage d'écran n'a pas d'historique à garder.
 *
 * `master_view` a une valeur par défaut le temps de la migration — les
 * évènements déjà en base doivent bien atterrir quelque part, et le lobby est
 * l'état d'une partie qui n'a rien de mieux à montrer. La colonne redevient
 * ensuite `NOT NULL` sans défaut : c'est le code qui pose la vue, pas la base.
 *
 * `master_focus_duel_id` n'a pas de clé étrangère vers `duel_duel` : Core ne
 * référence pas une entité de Duels autrement que par identifiant
 * (doc/01-architecture.md §3.4). Un duel effacé laisse une épingle morte, que
 * la règle d'élection du mur ignore d'elle-même.
 */
final class Version20260902101500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Écran maître : la vue projetée et le duel suivi';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE core_event ADD master_view VARCHAR(16) DEFAULT 'lobby' NOT NULL");
        $this->addSql('ALTER TABLE core_event ADD master_focus_duel_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE core_event ALTER master_view DROP DEFAULT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core_event DROP master_view');
        $this->addSql('ALTER TABLE core_event DROP master_focus_duel_id');
    }
}
