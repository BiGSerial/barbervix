<?php

namespace App\Support\Tenancy;

use App\Models\Organization;

/**
 * Senha do banco de cada barbearia (ADR-0009). Hoje cifrada no banco central; amanhã um cofre
 * (OpenBao, Secrets Manager) — só muda a implementação.
 */
interface TenantCredentials
{
    /** @return array{username: string, password: string} */
    public function for(Organization $organization): array;

    /**
     * Gera e guarda usuário e senha novos (provisionamento).
     *
     * @return array{username: string, password: string}
     */
    public function create(Organization $organization): array;

    /** Gera senha nova e guarda; quem chama aplica no Postgres na mesma operação. */
    public function rotate(Organization $organization): string;

    public function forget(Organization $organization): void;
}
