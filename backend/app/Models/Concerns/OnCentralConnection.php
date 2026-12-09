<?php

namespace App\Models\Concerns;

use App\Support\Tenancy\Tenancy;

/** Modelo do banco central (contas, registro das barbearias): nunca no banco de uma barbearia (ADR-0008). */
trait OnCentralConnection
{
    public function getConnectionName(): string
    {
        return Tenancy::central();
    }
}
