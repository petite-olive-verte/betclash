<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Les règles d'une partie passent sur la partie (#171) : `core_event.rules`,
 * en JSON, aux clés de `config/betclash.yaml`.
 *
 * Chaque partie déjà en base reçoit les règles que `betclash.yaml` donnait le
 * jour de cette migration, écrites ici en dur et non relues du fichier : une
 * migration rejouée plus tard doit rendre la même chose, même si le YAML a
 * bougé entre-temps. L'Olympiade du 10 octobre joue donc exactement comme
 * avant.
 */
final class Version20260930204151 extends AbstractMigration
{
    /** `config/betclash.yaml` au 30 septembre 2026, sections duels, teams, betting et titles. */
    private const string EDITION_RULES = <<<'JSON'
        {
            "duels": {"legs_to_win": 3, "points": {"3-0": 4, "3-1": 3, "3-2": 3, "2-3": 1, "1-3": 1, "0-3": 0}, "fixed_match_penalty": -3},
            "teams": {"size": 4, "legs_to_win": 3, "points": {"3-0": 4, "3-1": 3, "3-2": 3, "2-3": 1, "1-3": 1, "0-3": 0}},
            "betting": {"starting_tokens": 100, "max_stake_ratio": 0.2, "house_seed": 5, "rewards": {"duel_won": 10, "team_match_won": 10, "game_approved": 10, "best_game": 0}},
            "titles": ["duel_champion", "team_champion", "best_bettor", "best_creator", "absolute_champion"]
        }
        JSON;

    public function getDescription(): string
    {
        return 'Les règles de la partie vivent sur la partie : core_event.rules, rempli pour les parties existantes avec les valeurs du jour de betclash.yaml';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core_event ADD rules JSONB DEFAULT NULL');
        $this->addSql('UPDATE core_event SET rules = CAST(:rules AS JSONB)', ['rules' => self::EDITION_RULES]);
        $this->addSql('ALTER TABLE core_event ALTER rules SET NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE core_event DROP rules');
    }
}
