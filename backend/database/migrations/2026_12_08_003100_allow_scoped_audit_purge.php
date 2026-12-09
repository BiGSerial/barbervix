<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Auditoria e acertos de comissão continuam protegidos: UPDATE e TRUNCATE da auditoria sempre recusados,
 * acerto assinado não muda. DELETE só quando a própria transação declara qual barbearia está descartando
 * (set_config('barbervix.audit_purge_org', <id>, true)), e só as linhas dela: usado pela restauração da
 * demonstração (S4) e pela futura rotina de retenção.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION audit_logs_immutable() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE'
                   AND OLD.organization_id IS NOT NULL
                   AND current_setting('barbervix.audit_purge_org', true) = OLD.organization_id::text THEN
                    RETURN OLD;
                END IF;
                RAISE EXCEPTION 'audit_logs é somente inserção (%).', TG_OP;
            END;
            $$ LANGUAGE plpgsql;

            CREATE OR REPLACE FUNCTION commission_payouts_no_delete() RETURNS trigger AS $$
            BEGIN
                IF current_setting('barbervix.audit_purge_org', true) = OLD.organization_id::text THEN
                    RETURN OLD;
                END IF;
                RAISE EXCEPTION 'commission payouts are never deleted';
            END $$ LANGUAGE plpgsql;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION audit_logs_immutable() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'audit_logs é somente inserção (%).', TG_OP;
            END;
            $$ LANGUAGE plpgsql;

            CREATE OR REPLACE FUNCTION commission_payouts_no_delete() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'commission payouts are never deleted';
            END $$ LANGUAGE plpgsql;
        SQL);
    }
};
