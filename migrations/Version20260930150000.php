<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Component\Uid\Uuid;

/**
 * Le format « Les deux » disparaît (#149, ADR-031).
 *
 * Un jeu est 1v1 ou équipe, jamais les deux. Chaque jeu `both` devient un jeu
 * `duel`, sur sa propre ligne. Ceux qui étaient **approuvés**, donc au
 * catalogue des deux jours, reçoivent à côté un jumeau `team`, nommé
 * « <nom> en équipe », qui garde tout du jeu d'origine sauf son identifiant,
 * son nom et son format. Parrain et proposeur compris : c'est par le parrain
 * qu'un jeu est « le sien », et le parrain d'un jeu ne vote pas pour lui
 * (doc/10-securite.md §2). Un jeu retiré, proposé ou refusé n'était au
 * catalogue d'aucun jour : il n'a pas de jumeau.
 *
 * **Le côté équipe suit le jumeau** : les tours et matchs d'équipe, et les
 * bulletins des scrutins de portée `team_games`. Sans ça, le jumeau serait vu
 * comme non joué, et le même jeu se rejouerait le dimanche. Le côté duel et
 * les scrutins sans portée restent au jeu d'origine.
 *
 * **Aucune prime.** Le jumeau entre par SQL, sans `GameApproved` : rien
 * n'écrit au livre de comptes (ADR-003).
 *
 * La migration **s'arrête avant d'écrire** si un nom de jumeau est déjà pris,
 * par un jeu de n'importe quel statut, ou dépasse les 60 caractères de `name`.
 * Doctrine d'ADR-025 item 4 : elle ne renomme pas à la place d'un humain.
 */
final class Version20260930150000 extends AbstractMigration
{
    /** Ce que porte la colonne `name` (doc/02-base-de-donnees.md §7). */
    private const int NAME_MAX = 60;

    /** Le suffixe du jumeau, le même que celui des fixtures. */
    private const string TWIN_SUFFIX = ' en équipe';

    public function getDescription(): string
    {
        return 'Le format « Les deux » disparaît : chaque jeu both devient 1v1, et reçoit un jumeau équipe s\'il était au catalogue (#149)';
    }

    public function up(Schema $schema): void
    {
        /** @var list<array{id: string, event_id: string, name: string, event: string}> $approved */
        $approved = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT g.id, g.event_id, g.name, e.name AS event
              FROM game_game g
              JOIN core_event e ON e.id = g.event_id
             WHERE g.format = 'both' AND g.status = 'approved'
             ORDER BY e.name, g.name
            SQL);

        foreach ($approved as $game) {
            $twin = $game['name'].self::TWIN_SUFFIX;

            $this->abortIf(
                \mb_strlen($twin) > self::NAME_MAX,
                \sprintf('Dans la partie « %s », le jumeau de « %s » s\'appellerait « %s », plus de 60 caractères. Raccourcis le nom du jeu, puis relance.', $game['event'], $game['name'], $twin),
            );

            $taken = $this->connection->fetchOne(
                'SELECT COUNT(*) FROM game_game WHERE event_id = ? AND name = ?',
                [$game['event_id'], $twin],
            );

            $this->abortIf(
                0 < (int) $taken,
                \sprintf('Un jeu s\'appelle déjà « %s » dans la partie « %s » : le jumeau de « %s » ne peut pas prendre ce nom. Renomme l\'un des deux, puis relance.', $twin, $game['event'], $game['name']),
            );
        }

        foreach ($approved as $game) {
            $twin = Uuid::v7()->toRfc4122();

            $this->addSql(<<<'SQL'
                INSERT INTO game_game (id, event_id, name, material, rules, win_condition, format, leg_duration_min, status, reviewed_at, proposed_by, sponsor_id)
                SELECT :twin, event_id, name || :suffix, material, rules, win_condition, 'team', leg_duration_min, status, reviewed_at, proposed_by, sponsor_id
                  FROM game_game
                 WHERE id = :original
                SQL, ['twin' => $twin, 'suffix' => self::TWIN_SUFFIX, 'original' => $game['id']]);

            $this->addSql('UPDATE team_round SET game_id = :twin WHERE game_id = :original', ['twin' => $twin, 'original' => $game['id']]);
            $this->addSql('UPDATE team_match SET game_id = :twin WHERE game_id = :original', ['twin' => $twin, 'original' => $game['id']]);
            $this->addSql(<<<'SQL'
                UPDATE game_vote SET game_id = :twin
                 WHERE game_id = :original
                   AND phase_id IN (SELECT id FROM core_phase WHERE settings->>'scope' = 'team_games')
                SQL, ['twin' => $twin, 'original' => $game['id']]);
        }

        $this->addSql("UPDATE game_game SET format = 'duel' WHERE format = 'both'");
    }

    /**
     * Rien ne dit plus quels jeux étaient des jumeaux, ni quel côté un bulletin
     * votait : recréer « Les deux » inventerait des lignes. Le retour arrière
     * passe par une sauvegarde.
     */
    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Le format « Les deux » ne se recrée pas : restaure une sauvegarde prise avant cette migration.');
    }
}
