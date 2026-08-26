<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Le marché d'un duel : ses camps et ses mises (doc/02-base-de-donnees.md §6).
 *
 * Trois choses ne sont **pas** ici, et c'est voulu :
 * - la cagnotte d'un camp, qui se somme des mises actives et des apports de la
 *   maison plutôt que de vivre dans un compteur qu'un retrait pourrait fausser ;
 * - le solde d'un parieur, qui reste la somme du livre de comptes ;
 * - une clé étrangère vers le duel : c'est un autre module, on ne le désigne
 *   que par son identifiant (doc/01-architecture.md §3.4).
 */
final class Version20260826144047 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Marché, camps et mises : bet_market, bet_outcome, bet_bet';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE bet_market (id UUID NOT NULL, subject_type VARCHAR(16) NOT NULL, subject_id UUID NOT NULL, kind VARCHAR(16) NOT NULL, status VARCHAR(16) NOT NULL, max_stake_ratio NUMERIC(4, 3) NOT NULL, void_reason TEXT DEFAULT NULL, opened_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, closed_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, settled_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, voided_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, version INT DEFAULT 1 NOT NULL, event_id UUID NOT NULL, winning_outcome_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_7855A8C71F7E88B ON bet_market (event_id)');
        $this->addSql('CREATE INDEX IDX_7855A8C8FF6ABFF ON bet_market (winning_outcome_id)');
        $this->addSql('CREATE INDEX idx_bet_market_event_status ON bet_market (event_id, status)');
        // Un sujet n'a qu'un marché par type : un `DuelAnnounced` redistribué
        // ne peut pas ouvrir un second guichet sur le même duel.
        $this->addSql('CREATE UNIQUE INDEX uniq_bet_market_sujet ON bet_market (subject_type, subject_id, kind)');

        $this->addSql('CREATE TABLE bet_outcome (id UUID NOT NULL, label VARCHAR(40) NOT NULL, ref_participant_id UUID DEFAULT NULL, ref_team_id UUID DEFAULT NULL, ref_value VARCHAR(20) DEFAULT NULL, position SMALLINT NOT NULL, market_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_D868902E622F3F37 ON bet_outcome (market_id)');
        $this->addSql('CREATE INDEX idx_bet_outcome_market ON bet_outcome (market_id, position)');

        $this->addSql('CREATE TABLE bet_bet (id UUID NOT NULL, amount INT NOT NULL, status VARCHAR(16) NOT NULL, payout INT DEFAULT NULL, odds_at_placement NUMERIC(8, 3) NOT NULL, placed_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, withdrawn_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, settled_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, event_id UUID NOT NULL, market_id UUID NOT NULL, outcome_id UUID NOT NULL, participant_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_42F1702971F7E88B ON bet_bet (event_id)');
        $this->addSql('CREATE INDEX IDX_42F17029622F3F37 ON bet_bet (market_id)');
        $this->addSql('CREATE INDEX IDX_42F17029E6EE6D63 ON bet_bet (outcome_id)');
        $this->addSql('CREATE INDEX IDX_42F170299D1C3019 ON bet_bet (participant_id)');
        $this->addSql('CREATE INDEX idx_bet_bet_market_status ON bet_bet (market_id, status)');
        $this->addSql('CREATE INDEX idx_bet_bet_participant ON bet_bet (participant_id, event_id)');
        // Une mise porte sur au moins un jeton. L'entité le refuse déjà ; ceci
        // vaut aussi pour la console `psql` d'un dimanche matin.
        $this->addSql('ALTER TABLE bet_bet ADD CONSTRAINT chk_bet_bet_amount CHECK (amount > 0)');

        $this->addSql('ALTER TABLE bet_market ADD CONSTRAINT FK_7855A8C71F7E88B FOREIGN KEY (event_id) REFERENCES core_event (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE bet_market ADD CONSTRAINT FK_7855A8C8FF6ABFF FOREIGN KEY (winning_outcome_id) REFERENCES bet_outcome (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE bet_outcome ADD CONSTRAINT FK_D868902E622F3F37 FOREIGN KEY (market_id) REFERENCES bet_market (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE bet_bet ADD CONSTRAINT FK_42F1702971F7E88B FOREIGN KEY (event_id) REFERENCES core_event (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE bet_bet ADD CONSTRAINT FK_42F17029622F3F37 FOREIGN KEY (market_id) REFERENCES bet_market (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE bet_bet ADD CONSTRAINT FK_42F17029E6EE6D63 FOREIGN KEY (outcome_id) REFERENCES bet_outcome (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE bet_bet ADD CONSTRAINT FK_42F170299D1C3019 FOREIGN KEY (participant_id) REFERENCES core_participant (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE bet_bet DROP CONSTRAINT FK_42F1702971F7E88B');
        $this->addSql('ALTER TABLE bet_bet DROP CONSTRAINT FK_42F17029622F3F37');
        $this->addSql('ALTER TABLE bet_bet DROP CONSTRAINT FK_42F17029E6EE6D63');
        $this->addSql('ALTER TABLE bet_bet DROP CONSTRAINT FK_42F170299D1C3019');
        $this->addSql('ALTER TABLE bet_market DROP CONSTRAINT FK_7855A8C71F7E88B');
        $this->addSql('ALTER TABLE bet_market DROP CONSTRAINT FK_7855A8C8FF6ABFF');
        $this->addSql('ALTER TABLE bet_outcome DROP CONSTRAINT FK_D868902E622F3F37');
        $this->addSql('ALTER TABLE bet_bet DROP CONSTRAINT chk_bet_bet_amount');
        $this->addSql('DROP TABLE bet_bet');
        $this->addSql('DROP TABLE bet_market');
        $this->addSql('DROP TABLE bet_outcome');
    }
}
