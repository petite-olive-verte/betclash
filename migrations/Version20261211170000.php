<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Le moment des paris d'un match d'équipe (#294) : le match retient si son jeu
 * ouvre des paris, et quand le desk les a ouverts au mur.
 *
 * Les matchs publiés avant cette migration avaient déjà leur marché ouvert à
 * la publication : ils comptent comme ouverts, sinon le desk proposerait
 * d'ouvrir des paris qui le sont déjà.
 */
final class Version20261211170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Le moment des paris : team_match.opens_bets et bets_opened_at (#294)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE team_match ADD opens_bets BOOLEAN DEFAULT true NOT NULL');
        $this->addSql('ALTER TABLE team_match ADD bets_opened_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
        $this->addSql("UPDATE team_match m SET opens_bets = EXISTS (SELECT 1 FROM bet_market b WHERE b.subject_type = 'team_match' AND b.subject_id = m.id)");
        $this->addSql("UPDATE team_match m SET bets_opened_at = date_trunc('second', now()) WHERE m.opens_bets");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE team_match DROP bets_opened_at');
        $this->addSql('ALTER TABLE team_match DROP opens_bets');
    }
}
