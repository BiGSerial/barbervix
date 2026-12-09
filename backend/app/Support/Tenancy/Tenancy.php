<?php

namespace App\Support\Tenancy;

use App\Models\Organization;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Qual banco a requisição ou o job usa (ADR-0008). Com bancos por barbearia, entrar numa barbearia
 * aponta a conexão `tenant` para o banco dela e a torna a padrão: os modelos da operação seguem
 * sem mudança, e só contas e registro (User, Organization, índices) ficam fixos no central.
 * No modo de banco único, tudo aqui é transparente.
 */
final class Tenancy
{
    /** @var list<Organization> barbearias em que se entrou (permite entrar em outra e voltar) */
    private static array $stack = [];

    public static function enabled(): bool
    {
        return (bool) config('tenancy.databases');
    }

    public static function central(): string
    {
        return (string) config('tenancy.central_connection', 'pgsql');
    }

    public static function centralDb(): Connection
    {
        return DB::connection(self::central());
    }

    public static function current(): ?Organization
    {
        return self::$stack === [] ? null : self::$stack[array_key_last(self::$stack)];
    }

    /** Banco pronto para uso? No modo de banco único, sempre. */
    public static function available(Organization $organization): bool
    {
        return ! self::enabled() || $organization->db_status === 'ready';
    }

    public static function enter(Organization $organization): void
    {
        if (! self::enabled()) {
            return;
        }
        app(TenantDatabase::class)->connect($organization);
        DB::setDefaultConnection(TenantDatabase::CONNECTION);
        self::$stack[] = $organization;
    }

    public static function leave(): void
    {
        if (! self::enabled() || self::$stack === []) {
            return;
        }
        array_pop(self::$stack);
        $previous = self::current();
        if ($previous !== null) {
            app(TenantDatabase::class)->connect($previous);
        } else {
            DB::purge(TenantDatabase::CONNECTION);
            DB::setDefaultConnection(self::central());
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function run(Organization $organization, callable $callback): mixed
    {
        self::enter($organization);
        try {
            return $callback();
        } finally {
            self::leave();
        }
    }

    /**
     * Executa em cada barbearia (comandos agendados). No banco único, uma vez só, sem barbearia.
     *
     * @param  callable(?Organization): void  $callback
     */
    public static function each(callable $callback): void
    {
        if (! self::enabled()) {
            $callback(null);

            return;
        }
        $orgs = Organization::query()->where('db_status', 'ready')->orderBy('created_at')->get();
        foreach ($orgs as $org) {
            self::run($org, fn () => $callback($org));
        }
    }

    /** Só para testes: volta ao central sem barbearia. */
    public static function reset(): void
    {
        self::$stack = [];
        DB::setDefaultConnection(self::central());
    }
}
