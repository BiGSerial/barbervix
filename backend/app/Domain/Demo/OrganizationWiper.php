<?php

namespace App\Domain\Demo;

use App\Domain\Ledger\ChartOfAccounts;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Apaga toda a operação de uma barbearia (S4, D3), na ordem das chaves estrangeiras: primeiro as
 * tabelas sem `organization_id` (pela chave da tabela mãe), depois as demais, filhas antes das mães.
 * Registro, contas e índices centrais ficam. Usa a conexão padrão: banco único ou banco da barbearia.
 */
final class OrganizationWiper
{
    /** Tabelas do central ou que guardam registro/contas: nunca apagadas aqui. */
    private const KEEP = ['organizations', 'users', 'organization_user', 'invitation_index', 'platform_admins', 'platform_audit_logs',
        'tenant_credentials', 'reserved_subdomains', 'migrations', 'sessions', 'password_reset_tokens', 'personal_access_tokens',
        'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs',
        // 1.38: cobrança e consumo da BarberVix (central)
        'plans', 'subscriptions', 'invoices', 'organization_usage_daily', 'mail_deliveries'];

    /** @return array<string, int> linhas apagadas por tabela */
    public function wipe(string $organizationId): array
    {
        if (DB::transactionLevel() === 0) {
            throw new RuntimeException('Apagar a operação só dentro de uma transação.');
        }
        // Auditoria: o gatilho só libera apagar as linhas desta barbearia, e só nesta transação.
        DB::select("SELECT set_config('barbervix.audit_purge_org', ?, true)", [$organizationId]);
        $withOrg = array_values(array_diff($this->tablesWithOrganization(), self::KEEP));
        $fks = $this->foreignKeys();
        $deleted = [];

        // Tabelas sem organization_id entram pela chave de uma tabela mãe que tem (ex.: itens da comanda).
        $via = []; // tabela => [[coluna, mãe], ...]: qualquer uma que leve à barbearia
        foreach ($fks as $fk) {
            if (! in_array($fk['table'], $withOrg, true) && ! in_array($fk['table'], self::KEEP, true) && in_array($fk['ref'], $withOrg, true)) {
                $via[$fk['table']][] = [$fk['column'], $fk['ref']];
            }
        }
        $all = array_merge($withOrg, array_keys($via));

        // Filhas antes das mães: só apaga uma tabela quando nenhuma outra que falta aponta para ela.
        $parents = array_fill_keys($all, []);
        foreach ($fks as $fk) {
            if (isset($parents[$fk['table']]) && isset($parents[$fk['ref']]) && $fk['table'] !== $fk['ref']) {
                $parents[$fk['table']][] = $fk['ref'];
            }
        }
        $remaining = $all;
        while ($remaining !== []) {
            $leaves = array_values(array_filter($remaining, function (string $t) use ($remaining, $parents) {
                foreach ($remaining as $other) {
                    if ($other !== $t && in_array($t, $parents[$other], true)) {
                        return false;
                    }
                }

                return true;
            }));
            if ($leaves === []) {
                throw new RuntimeException('Ciclo de chaves estrangeiras entre: '.implode(', ', $remaining));
            }
            foreach ($leaves as $table) {
                $query = DB::table($table);
                if (isset($via[$table])) {
                    $query->where(function ($q) use ($via, $table, $organizationId) {
                        foreach ($via[$table] as [$column, $parent]) {
                            $q->orWhereIn($column, DB::table($parent)->select('id')->where('organization_id', $organizationId));
                        }
                    });
                } else {
                    $query->where('organization_id', $organizationId);
                }
                $deleted[$table] = $query->delete();
            }
            $remaining = array_values(array_diff($remaining, $leaves));
        }

        ChartOfAccounts::forget(); // ids do plano de contas mudam na nova semeadura

        return array_filter($deleted);
    }

    /** @return list<string> */
    private function tablesWithOrganization(): array
    {
        return array_values(array_map(fn ($r) => (string) $r->table_name, DB::select(
            "SELECT c.table_name FROM information_schema.columns c JOIN information_schema.tables t
              ON t.table_name = c.table_name AND t.table_schema = c.table_schema
             WHERE c.table_schema = 'public' AND c.column_name = 'organization_id' AND t.table_type = 'BASE TABLE'")));
    }

    /** @return list<array{table: string, column: string, ref: string}> */
    private function foreignKeys(): array
    {
        return array_values(array_map(fn ($r) => ['table' => (string) $r->tbl, 'column' => (string) $r->col, 'ref' => (string) $r->ref], DB::select(
            "SELECT cl.relname AS tbl, a.attname AS col, rf.relname AS ref
               FROM pg_constraint co
               JOIN pg_class cl ON cl.oid = co.conrelid
               JOIN pg_class rf ON rf.oid = co.confrelid
               JOIN pg_namespace n ON n.oid = cl.relnamespace
               JOIN pg_attribute a ON a.attrelid = co.conrelid AND a.attnum = co.conkey[1]
              WHERE co.contype = 'f' AND n.nspname = 'public'")));
    }
}
