<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Les bulletins des scrutins (MVP-23, doc/02-base-de-donnees.md §7).
 *
 * Une ligne = un jeu classé par un votant dans un scrutin. Les deux index
 * uniques du §7 disent la règle du bulletin : un rang ne se donne qu'une
 * fois, un jeu ne se classe qu'une fois. C'est aussi pourquoi refaire son
 * bulletin l'efface et le réécrit — échanger deux rangs en place les
 * violerait.
 *
 * Le `CHECK` sur `rank` fige le barème 3·2·1 dans la base : le domaine ne
 * produit jamais autre chose, et un import ou un `psql` du dimanche matin non
 * plus.
 *
 * L'interdiction de voter pour son propre jeu **n'est pas ici** : elle demande
 * une jointure sur `game_game`, ce qu'un `CHECK` ne peut pas faire. Le §7 le
 * dit et la renvoie à `Games\Service\CastVote`, qui la porte, avec son test.
 *
 * Pas de colonne `points` : elle se déduit du rang (`4 - rank`), et une
 * colonne calculée qu'on peut désaccorder de son rang est une colonne de
 * trop.
 */
final class Version20260904230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Bulletins des votes 3·2·1 (MVP-23)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE game_vote (
                id UUID NOT NULL,
                event_id UUID NOT NULL,
                phase_id UUID NOT NULL,
                voter_id UUID NOT NULL,
                game_id UUID NOT NULL,
                rank SMALLINT NOT NULL,
                cast_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT chk_game_vote_rank CHECK (rank BETWEEN 1 AND 3)
            )
            SQL);
        $this->addSql('CREATE INDEX IDX_B105E94871F7E88B ON game_vote (event_id)');
        $this->addSql('CREATE INDEX IDX_B105E94899091188 ON game_vote (phase_id)');
        $this->addSql('CREATE INDEX IDX_B105E948EBB4B8AD ON game_vote (voter_id)');
        $this->addSql('CREATE INDEX IDX_B105E948E48FD905 ON game_vote (game_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_game_vote_rank ON game_vote (phase_id, voter_id, rank)');
        $this->addSql('CREATE UNIQUE INDEX uniq_game_vote_game ON game_vote (phase_id, voter_id, game_id)');

        $this->addSql('ALTER TABLE game_vote ADD CONSTRAINT FK_B105E94871F7E88B FOREIGN KEY (event_id) REFERENCES core_event (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE game_vote ADD CONSTRAINT FK_B105E94899091188 FOREIGN KEY (phase_id) REFERENCES core_phase (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE game_vote ADD CONSTRAINT FK_B105E948EBB4B8AD FOREIGN KEY (voter_id) REFERENCES core_participant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE game_vote ADD CONSTRAINT FK_B105E948E48FD905 FOREIGN KEY (game_id) REFERENCES game_game (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE game_vote DROP CONSTRAINT FK_B105E94871F7E88B');
        $this->addSql('ALTER TABLE game_vote DROP CONSTRAINT FK_B105E94899091188');
        $this->addSql('ALTER TABLE game_vote DROP CONSTRAINT FK_B105E948EBB4B8AD');
        $this->addSql('ALTER TABLE game_vote DROP CONSTRAINT FK_B105E948E48FD905');
        $this->addSql('DROP TABLE game_vote');
    }
}
