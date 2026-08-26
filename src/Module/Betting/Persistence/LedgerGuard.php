<?php

declare(strict_types=1);

namespace App\Module\Betting\Persistence;

/**
 * Le filet posé dans PostgreSQL sous le livre de comptes : `UPDATE`, `DELETE`
 * et `TRUNCATE` y lèvent une exception (doc/02-base-de-donnees.md §7). Le code
 * n'offre déjà aucun moyen de réécrire une ligne ; ceci vaut aussi pour la
 * console `psql` d'un dimanche matin.
 *
 * Le SQL vit ici, et pas seulement dans la migration, parce que la suite
 * fonctionnelle monte son schéma par `SchemaTool` : sans ça, elle testerait
 * une table sans trigger.
 *
 * @internal aux migrations et aux tests
 */
final class LedgerGuard
{
    public const string FUNCTION_NAME = 'bet_ledger_entry_append_only';

    private function __construct()
    {
    }

    /**
     * @return list<string>
     */
    public static function install(): array
    {
        return [
            <<<'SQL'
                CREATE OR REPLACE FUNCTION bet_ledger_entry_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'bet_ledger_entry est append-only : % refusé.', TG_OP
                        USING ERRCODE = 'restrict_violation';
                END;
                $$ LANGUAGE plpgsql
                SQL,
            <<<'SQL'
                CREATE TRIGGER bet_ledger_entry_no_rewrite
                    BEFORE UPDATE OR DELETE ON bet_ledger_entry
                    FOR EACH ROW EXECUTE FUNCTION bet_ledger_entry_append_only()
                SQL,
            <<<'SQL'
                CREATE TRIGGER bet_ledger_entry_no_truncate
                    BEFORE TRUNCATE ON bet_ledger_entry
                    FOR EACH STATEMENT EXECUTE FUNCTION bet_ledger_entry_append_only()
                SQL,
        ];
    }

    /**
     * @return list<string>
     */
    public static function uninstall(): array
    {
        return [
            'DROP TRIGGER IF EXISTS bet_ledger_entry_no_truncate ON bet_ledger_entry',
            'DROP TRIGGER IF EXISTS bet_ledger_entry_no_rewrite ON bet_ledger_entry',
            'DROP FUNCTION IF EXISTS bet_ledger_entry_append_only()',
        ];
    }
}
