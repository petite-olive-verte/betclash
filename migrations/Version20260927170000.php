<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Plusieurs tours par jeu, et l'exempt devient un joker (MVP-13c, #123,
 * doc/02-base-de-donnees.md §4).
 *
 * Deux énoncés, un par moitié du ticket.
 *
 * `uniq_duel_round_jeu (event_id, game_id)` **saute sans remplaçant**. C'était la
 * traduction en base de « un tour = un jeu » (#99) ; un jeu donne désormais
 * autant de tours qu'il faut pour que chacun affronte tous les autres dessus.
 * Un index `(event_id, game_id, number)` serait décoratif : le numéro est déjà
 * unique par phase (`uniq_duel_round_numero`), et c'est lui qui tient la course
 * que l'unique visait — deux publications simultanées calculent le même numéro,
 * donc l'une des deux le heurte.
 *
 * `duel_duel.status` passe de `bye` à `joker`. Ce n'est pas qu'un mot : l'exempt
 * se reposait, le joker joue son passage et ne compte pour rien. Les lignes
 * déjà en base changent d'étiquette mais gardent leur `position` nulle — elles
 * n'ont pas passé, et rien ne réécrit une file d'hier.
 */
final class Version20260927170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Plusieurs tours par jeu, et l\'exempt devient un joker (MVP-13c)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            DROP INDEX uniq_duel_round_jeu
            SQL);

        $this->addSql(<<<'SQL'
            UPDATE duel_duel SET status = 'joker' WHERE status = 'bye'
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE duel_duel SET status = 'bye' WHERE status = 'joker'
            SQL);

        // Le retour en arrière suppose qu'aucun jeu ne porte deux tours : sous
        // l'ancien modèle c'était vrai, et si ça ne l'est plus, mieux vaut que
        // l'index refuse de se créer qu'un humain découvre la perte plus tard.
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_duel_round_jeu ON duel_round (event_id, game_id)
            SQL);
    }
}
