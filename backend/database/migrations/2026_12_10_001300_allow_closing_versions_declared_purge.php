<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Versões de encerramento continuam somente inclusão, mas, como o registro financeiro, podem ser
 * apagadas no descarte declarado da barbearia (restaurar demonstração, S4) — só dentro da transação
 * que marcou `barbervix.audit_purge_org` com o id dela.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION period_closing_versions_immutable() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' AND current_setting('barbervix.audit_purge_org', true) = OLD.organization_id::text THEN
                    RETURN OLD;
                END IF;
                RAISE EXCEPTION 'period_closing_versions é somente inclusão';
            END;
            $$ LANGUAGE plpgsql;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION period_closing_versions_immutable() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'period_closing_versions é somente inclusão';
            END;
            $$ LANGUAGE plpgsql;
        SQL);
    }
};
