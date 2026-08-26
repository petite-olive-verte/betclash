<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Module\Betting\Persistence\LedgerGuard;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Le livre de comptes, et le filet qui le rend vraiment append-only
 * (doc/02-base-de-donnees.md §7). Le solde d'un participant n'est stocké nulle
 * part : il se somme depuis cette table.
 *
 * Le trigger refuse `UPDATE`, `DELETE` et `TRUNCATE` — son SQL vit dans
 * `LedgerGuard` pour que la suite fonctionnelle, qui monte son schéma par
 * `SchemaTool`, teste la même table que la production.
 */
final class Version20260826133730 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ledger append-only : bet_ledger_entry et son trigger anti-réécriture';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE bet_ledger_entry (id UUID NOT NULL, amount INT NOT NULL, kind VARCHAR(32) NOT NULL, reference_type VARCHAR(32) DEFAULT NULL, reference_id UUID DEFAULT NULL, idempotency_key VARCHAR(80) NOT NULL, memo VARCHAR(120) NOT NULL, created_by UUID DEFAULT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, event_id UUID NOT NULL, participant_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_E1282AC571F7E88B ON bet_ledger_entry (event_id)');
        $this->addSql('CREATE INDEX IDX_E1282AC59D1C3019 ON bet_ledger_entry (participant_id)');
        $this->addSql('CREATE INDEX idx_bet_ledger_entry_participant ON bet_ledger_entry (participant_id, event_id)');
        $this->addSql('CREATE INDEX idx_bet_ledger_entry_reference ON bet_ledger_entry (event_id, reference_type, reference_id)');
        // La clé d'idempotence : un règlement rejoué n'écrit pas deux fois.
        $this->addSql('CREATE UNIQUE INDEX uniq_bet_ledger_entry_idempotency ON bet_ledger_entry (idempotency_key)');
        $this->addSql('ALTER TABLE bet_ledger_entry ADD CONSTRAINT FK_E1282AC571F7E88B FOREIGN KEY (event_id) REFERENCES core_event (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE bet_ledger_entry ADD CONSTRAINT FK_E1282AC59D1C3019 FOREIGN KEY (participant_id) REFERENCES core_participant (id) ON DELETE CASCADE NOT DEFERRABLE');

        foreach (LedgerGuard::install() as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        foreach (LedgerGuard::uninstall() as $sql) {
            $this->addSql($sql);
        }

        $this->addSql('ALTER TABLE bet_ledger_entry DROP CONSTRAINT FK_E1282AC571F7E88B');
        $this->addSql('ALTER TABLE bet_ledger_entry DROP CONSTRAINT FK_E1282AC59D1C3019');
        $this->addSql('DROP TABLE bet_ledger_entry');
    }
}
