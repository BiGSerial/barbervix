<?php

namespace App\Support\Tenancy;

use App\Models\Organization;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Banco de cada barbearia (ADR-0008): nome pelo UUID, usuário próprio, conexão `tenant` por
 * requisição ou job. Criar e apagar usam a conexão administrativa, fora de qualquer transação.
 */
final class TenantDatabase
{
    public const CONNECTION = 'tenant';

    private const ADMIN = 'tenant_admin';

    public function __construct(private readonly TenantCredentials $credentials) {}

    /** bv_t_<uuid sem hífens>: nunca vem do nome ou do endereço digitado. */
    public static function nameFor(Organization $organization): string
    {
        $name = 'bv_t_'.str_replace('-', '', strtolower($organization->id));
        if (! preg_match('/^bv_t_[0-9a-f]{32}$/', $name)) {
            throw new RuntimeException('Identificador de barbearia inválido.');
        }

        return $name;
    }

    /** Cria usuário e banco (se ainda não existirem) e roda as migrations. Pode ser repetido. */
    public function provision(Organization $organization): void
    {
        $name = self::nameFor($organization);
        ['username' => $user, 'password' => $password] = $this->credentials->create($organization);
        $admin = $this->admin();
        $quotedPassword = $admin->getPdo()->quote($password);
        if (! $admin->selectOne('SELECT 1 AS ok FROM pg_roles WHERE rolname = ?', [$user])) {
            $admin->statement("CREATE ROLE \"{$user}\" LOGIN PASSWORD {$quotedPassword}");
        } else {
            $admin->statement("ALTER ROLE \"{$user}\" LOGIN PASSWORD {$quotedPassword}");
        }
        // PostgreSQL 16+ não dá SET ROLE automaticamente ao CREATEROLE que cria a role.
        // Conceda só SET: sem herdar privilégios do tenant nem propagar ADMIN OPTION.
        $adminRole = (string) $admin->selectOne('SELECT current_user AS name')->name;
        $admin->statement(
            'GRANT '.$this->quoteIdentifier($user).' TO '.$this->quoteIdentifier($adminRole).' WITH ADMIN FALSE, INHERIT FALSE, SET TRUE'
        );
        if (! $admin->selectOne('SELECT 1 AS ok FROM pg_database WHERE datname = ?', [$name])) {
            $admin->statement("CREATE DATABASE \"{$name}\" OWNER \"{$user}\" ENCODING 'UTF8' TEMPLATE template0");
        }
        // Só o dono do banco conecta (ninguém de outra barbearia).
        $admin->statement('SET ROLE '.$this->quoteIdentifier($user));
        try {
            $admin->statement("REVOKE CONNECT ON DATABASE \"{$name}\" FROM PUBLIC");
        } finally {
            $admin->statement('RESET ROLE');
        }
        // Extensões que as migrations usam (exclusão de sobreposição de horários), criadas pelo administrador.
        config(['database.connections.tenant_admin_db' => array_merge(config('database.connections.pgsql'), config('tenancy.admin'), ['database' => $name])]);
        $extensionConnection = DB::connection('tenant_admin_db');
        try {
            $extensionConnection->statement('SET ROLE '.$this->quoteIdentifier($user));
            $extensionConnection->statement('CREATE EXTENSION IF NOT EXISTS btree_gist');
        } finally {
            DB::purge('tenant_admin_db');
        }

        $this->connect($organization);
        Artisan::call('migrate', ['--database' => self::CONNECTION, '--force' => true]);
    }

    /** Roda as migrations pendentes no banco da barbearia. */
    public function migrate(Organization $organization): string
    {
        $this->connect($organization);
        Artisan::call('migrate', ['--database' => self::CONNECTION, '--force' => true]);

        return trim(Artisan::output());
    }

    /** Aponta a conexão `tenant` para o banco da barbearia. */
    public function connect(Organization $organization): void
    {
        ['username' => $user, 'password' => $password] = $this->credentials->for($organization);
        config(['database.connections.'.self::CONNECTION => array_merge(config('database.connections.pgsql'), [
            'database' => self::nameFor($organization), 'username' => $user, 'password' => $password,
        ])]);
        DB::purge(self::CONNECTION);
    }

    /** Senha nova no Postgres e no central, juntas. */
    public function rotate(Organization $organization): void
    {
        $user = self::nameFor($organization);
        $password = $this->credentials->rotate($organization);
        $this->admin()->statement("ALTER ROLE \"{$user}\" PASSWORD ".$this->admin()->getPdo()->quote($password));
        DB::purge(self::CONNECTION);
    }

    /** Apaga banco e usuário (encerramento e testes). */
    public function drop(Organization $organization): void
    {
        $name = self::nameFor($organization);
        DB::purge(self::CONNECTION);
        $admin = $this->admin();
        $admin->statement('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = ? AND pid <> pg_backend_pid()', [$name]);
        $admin->statement("DROP DATABASE IF EXISTS \"{$name}\"");
        $admin->statement("DROP ROLE IF EXISTS \"{$name}\"");
        $this->credentials->forget($organization);
    }

    public static function exists(Organization $organization): bool
    {
        return (bool) app(self::class)->admin()->selectOne('SELECT 1 AS ok FROM pg_database WHERE datname = ?', [self::nameFor($organization)]);
    }

    private function quoteIdentifier(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }

    private function admin(): Connection
    {
        if (config('database.connections.'.self::ADMIN) === null) {
            config(['database.connections.'.self::ADMIN => array_merge(config('database.connections.pgsql'), config('tenancy.admin'))]);
        }

        return DB::connection(self::ADMIN);
    }
}
