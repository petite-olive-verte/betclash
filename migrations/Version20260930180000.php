<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Un seul vote du meilleur jeu, le dimanche soir (décision de l'organisateur
 * du 30 septembre 2026).
 *
 * Chaque joueur n'amène qu'un jeu, 1v1 ou équipe : deux scrutins, un par
 * format, ne départageaient plus rien. Le programme perd donc le vote du
 * samedi soir, et celui du dimanche porte sur tout le catalogue, juste avant
 * la remise des prix.
 *
 * Une partie n'est réécrite que si son vote du samedi est encore **à venir**.
 * S'il s'est ouvert, la partie se joue sous l'ancien programme et on n'y
 * touche pas : des bulletins y sont peut-être déjà, et une phase active ne se
 * supprime pas sous les pieds de la salle. Rien d'autre n'est effacé — une
 * phase à venir n'a ni bulletin ni marché.
 *
 * Les positions sont resserrées en deux temps, par un décalage : l'index
 * unique `uniq_core_phase_position` est vérifié ligne à ligne, et un `- 1`
 * direct heurterait la phase suivante.
 */
final class Version20260930180000 extends AbstractMigration
{
    /** Le libellé que les fixtures donnaient au vote du dimanche. */
    private const string OLD_SUNDAY_LABEL = 'Dimanche — meilleur jeu d\'équipe';

    private const string NEW_SUNDAY_LABEL = 'Dimanche soir — vote du meilleur jeu';

    /** Plus grand que tout programme : les positions décalées ne croisent rien. */
    private const int SHIFT = 1000;

    public function getDescription(): string
    {
        return 'Un seul vote du meilleur jeu, le dimanche soir, sur tout le catalogue : le vote du samedi disparaît des programmes qui ne l\'ont pas encore ouvert';
    }

    public function up(Schema $schema): void
    {
        /** @var list<array{id: string, event_id: string, position: int|string}> $saturdayBallots */
        $saturdayBallots = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT id, event_id, position
              FROM core_phase
             WHERE kind = 'vote' AND status = 'pending' AND settings->>'scope' = 'duel_games'
            SQL);

        foreach ($saturdayBallots as $ballot) {
            $params = ['event' => $ballot['event_id'], 'position' => (int) $ballot['position'], 'shift' => self::SHIFT];

            $this->addSql('DELETE FROM core_phase WHERE id = :id', ['id' => $ballot['id']]);
            $this->addSql('UPDATE core_phase SET position = position + :shift WHERE event_id = :event AND position > :position', $params);
            $this->addSql('UPDATE core_phase SET position = position - :shift - 1 WHERE event_id = :event AND position > :shift', $params);

            $this->addSql(<<<'SQL'
                UPDATE core_phase
                   SET settings = (settings::jsonb || '{"scope": "all_games"}'::jsonb)::json,
                       label = CASE WHEN label = :old THEN :new ELSE label END
                 WHERE event_id = :event AND kind = 'vote' AND status = 'pending' AND settings->>'scope' = 'team_games'
                SQL, ['event' => $ballot['event_id'], 'old' => self::OLD_SUNDAY_LABEL, 'new' => self::NEW_SUNDAY_LABEL]);
        }
    }

    /**
     * Le vote du samedi ne se recrée pas : son heure, son libellé et sa place
     * dans chaque programme ne sont plus nulle part. Le retour arrière passe
     * par une sauvegarde.
     */
    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Le vote du samedi ne se recrée pas : restaure une sauvegarde prise avant cette migration.');
    }
}
