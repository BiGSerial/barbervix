<?php

namespace App\Actions\Agenda;

use App\Audit\AuditLogger;
use App\Domain\Counterparties\CounterpartyLinks;
use App\Domain\Queue\DisplayName;
use App\Exceptions\BusinessRuleException;
use App\Models\Client;
use App\Support\Contact\Phone;
use App\Support\Security\BlindIndex;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Cadastro mínimo de cliente (regras C1–C3). Contatos nunca vão para a auditoria. */
final class SaveClient
{
    public function __construct(private readonly AuditLogger $audit, private readonly BlindIndex $index) {}

    /** @param  array<string, mixed>  $data */
    public function handle(array $data, ?Client $client, string $actorId): Client
    {
        $fields = [];
        if (array_key_exists('name', $data)) {
            $fields['name'] = trim(preg_replace('/\s+/', ' ', (string) $data['name']) ?? '');
        }
        if (array_key_exists('display_name', $data)) {
            $fields['display_name'] = DisplayName::clean(is_string($data['display_name']) ? $data['display_name'] : null); // 1.12, N1
        }
        if (array_key_exists('phone', $data)) {
            $raw = trim((string) ($data['phone'] ?? ''));
            $phone = $raw === '' ? null : Phone::normalize($raw);
            if ($raw !== '' && $phone === null) {
                throw new BusinessRuleException('invalid_phone', 'Telefone inválido. Use DDD + número, ex.: (27) 99999-8888.', 422, ['phone' => ['Telefone inválido.']]);
            }
            $fields['phone'] = $phone;
        }
        if (array_key_exists('email', $data)) {
            $email = trim((string) ($data['email'] ?? ''));
            $fields['email'] = $email === '' ? null : $email;
        }
        if (array_key_exists('status', $data)) {
            $fields['status'] = (string) $data['status'];
        }

        $this->assertUnique($fields, $client);

        try {
            return DB::transaction(function () use ($fields, $client, $actorId) {
                if ($client === null) {
                    $client = Client::create([...$fields, 'created_by' => $actorId]);
                    CounterpartyLinks::syncClient($client);
                    $this->audit->record('client.created', $client, null, $this->describe($client, array_keys($fields)));

                    return $client;
                }
                $before = ['name' => $client->name, 'display_name' => $client->display_name, 'status' => $client->status];
                $client->fill($fields)->save();
                if ($client->wasChanged(['name', 'status'])) {
                    CounterpartyLinks::syncClient($client);
                }
                $after = ['name' => $client->name, 'display_name' => $client->display_name, 'status' => $client->status];
                $old = array_diff_assoc($before, $after);
                $new = array_intersect_key($after, $old);
                foreach (['phone' => 'phone_hash', 'email' => 'email_hash'] as $field => $hash) {
                    if ($client->wasChanged($hash)) {
                        $old[$field] = '(alterado)';
                        $new[$field] = '(alterado)';
                    }
                }
                if ($old !== []) {
                    $this->audit->record('client.updated', $client, $old, $new);
                }

                return $client;
            });
        } catch (UniqueConstraintViolationException) {
            // Corrida entre duas recepções: refaz a checagem para devolver o cliente existente.
            $this->assertUnique($fields, $client);
            throw new BusinessRuleException('client_taken', 'Já existe um cliente com este contato.', 409);
        }
    }

    /** @param  array<string, mixed>  $fields */
    private function assertUnique(array $fields, ?Client $client): void
    {
        $checks = [
            'phone' => fn (string $v) => ['phone_hash', $this->index->phone($v), 'client_phone_taken', 'Já existe um cliente com este telefone.'],
            'email' => fn (string $v) => ['email_hash', $this->index->email($v), 'client_email_taken', 'Já existe um cliente com este e-mail.'],
        ];
        foreach ($checks as $field => $make) {
            if (! isset($fields[$field])) {
                continue;
            }
            [$column, $hash, $code, $message] = $make((string) $fields[$field]);
            $existing = Client::query()->where($column, $hash)->when($client, fn ($q) => $q->whereKeyNot($client->id))->first();
            if ($existing) {
                throw new BusinessRuleException($code, $message, 409, null, ['client' => ['id' => $existing->id, 'name' => $existing->name]]);
            }
        }
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private function describe(Client $client, array $fields): array
    {
        return array_filter([
            'name' => $client->name,
            'phone' => in_array('phone', $fields, true) && $client->phone ? '(informado)' : null,
            'email' => in_array('email', $fields, true) && $client->email ? '(informado)' : null,
        ]);
    }
}
