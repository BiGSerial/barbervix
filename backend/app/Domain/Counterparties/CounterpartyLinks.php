<?php

namespace App\Domain\Counterparties;

use App\Models\Client;
use App\Models\Counterparty;
use App\Models\Professional;

/**
 * Reaproveita os cadastros existentes (1.24a): todo cliente e todo profissional tem uma contraparte
 * ligada, que acompanha o nome e a situação. Documento e endereço só entram quando informados.
 */
final class CounterpartyLinks
{
    public static function syncClient(Client $client): Counterparty
    {
        $c = Counterparty::query()->where('client_id', $client->id)->first() ?? new Counterparty(['kind' => 'person', 'roles' => [CounterpartyRole::Client->value]]);
        $c->client_id = $client->id;
        $c->name = mb_substr($client->name, 0, 120);
        $c->status = $client->status === 'active' ? 'active' : 'inactive';
        if (! $c->hasRole(CounterpartyRole::Client)) {
            $c->roles = [...$c->roles, CounterpartyRole::Client->value];
        }
        $c->save();

        return $c;
    }

    public static function syncProfessional(Professional $professional): Counterparty
    {
        $c = Counterparty::query()->where('professional_id', $professional->id)->first() ?? new Counterparty(['kind' => 'person', 'roles' => [CounterpartyRole::Professional->value]]);
        $c->professional_id = $professional->id;
        if (! $c->exists || $c->name === '') {
            $c->name = mb_substr($professional->membership->user->name ?? $professional->display_name, 0, 120);
        }
        $c->status = $professional->isActive() ? 'active' : 'inactive';
        if (! $c->hasRole(CounterpartyRole::Professional)) {
            $c->roles = [...$c->roles, CounterpartyRole::Professional->value];
        }
        $c->save();

        return $c;
    }
}
