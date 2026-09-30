<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Le mur tient le verdict d'un match d'équipe jusqu'à « Match suivant » (#146,
 * ADR-030, doc/02-base-de-donnees.md §3).
 *
 * `core_event.master_focus_match_id` est la jumelle de `master_focus_duel_id` :
 * elle dit à quoi le mur est accroché, le temps que la salle lise le verdict.
 * Nullable — un mur qui n'est accroché à rien suit la règle d'élection — et
 * **sans clé étrangère**, comme sa jumelle : le match d'équipe appartient à un
 * autre module, et la partie n'a pas à en connaître la table
 * (doc/01-architecture.md §3.4).
 *
 * Aucune reprise de données : une accroche absente est exactement ce qu'une
 * partie d'hier doit porter, et la règle d'élection ne change pas de résultat
 * tant qu'il n'y en a pas.
 */
final class Version20260930140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Le mur s\'accroche au verdict d\'un match : master_focus_match_id (#146)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE core_event ADD master_focus_match_id UUID DEFAULT NULL
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE core_event DROP master_focus_match_id
            SQL);
    }
}
