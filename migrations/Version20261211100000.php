<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Chaque jeu choisit son mode de score et s'il ouvre des paris (#276). Les
 * jeux existants gardent ce qu'ils faisaient : manches gagnantes, avec paris.
 */
final class Version20261211100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Réglages par jeu : game_game.scoring et game_game.opens_bets (#276)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE game_game ADD scoring VARCHAR(16) DEFAULT 'legs' NOT NULL");
        $this->addSql('ALTER TABLE game_game ADD opens_bets BOOLEAN DEFAULT true NOT NULL');
        // Les invariants de `Game::configure()`, posés aussi sur la ligne : un
        // import ou un `psql` ne les contourne pas (comme chk_game_vote_rank).
        $this->addSql("ALTER TABLE game_game ADD CONSTRAINT chk_game_game_scoring CHECK (scoring IN ('legs', 'points', 'last_standing'))");
        $this->addSql("ALTER TABLE game_game ADD CONSTRAINT chk_game_game_scoring_team CHECK (scoring = 'legs' OR format = 'team')");
        $this->addSql("ALTER TABLE game_game ADD CONSTRAINT chk_game_game_last_standing_bets CHECK (scoring <> 'last_standing' OR NOT opens_bets)");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE game_game DROP CONSTRAINT chk_game_game_last_standing_bets');
        $this->addSql('ALTER TABLE game_game DROP CONSTRAINT chk_game_game_scoring_team');
        $this->addSql('ALTER TABLE game_game DROP CONSTRAINT chk_game_game_scoring');
        $this->addSql('ALTER TABLE game_game DROP scoring');
        $this->addSql('ALTER TABLE game_game DROP opens_bets');
    }
}
