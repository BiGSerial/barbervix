<?php

namespace App\Audit;

use App\Domain\Offline\OfflineReplay;
use App\Models\AuditLog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Grava auditoria de ações críticas. Chamado explicitamente pelas Actions,
 * dentro da mesma transação da alteração (se a alteração falhar, a auditoria
 * também não é gravada; se a auditoria falhar, a alteração é desfeita).
 */
final class AuditLogger
{
    /** Campos nunca gravados em auditoria (segredos e dados pessoais desnecessários). */
    private const REDACTED = ['password', 'remember_token', 'email', 'email_hash', 'phone', 'phone_hash', 'tax_id', 'tax_id_hash', 'cpf', 'access_token', 'refresh_token'];

    public function __construct(
        private readonly TenantContext $context,
        private readonly Request $request,
    ) {}

    /**
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     */
    public function record(
        string $action,
        ?Model $subject = null,
        ?array $old = null,
        ?array $new = null,
        ?string $unitId = null,
        ?string $organizationId = null,
        ?string $actorUserId = null,
    ): AuditLog {
        $log = new AuditLog([
            'organization_id' => $organizationId ?? ($this->context->has() ? $this->context->organizationId() : null),
            'unit_id' => $unitId,
            'actor_user_id' => $actorUserId ?? $this->request->user()?->getAuthIdentifier(),
            'action' => $action,
            'auditable_type' => $subject ? class_basename($subject) : null,
            'auditable_id' => $subject?->getKey(),
            'old_values' => $old === null ? null : $this->redact($old),
            'new_values' => $new === null ? null : $this->redact($new),
            'request_id' => $this->request->attributes->get('request_id'),
            'ip_address' => $this->request->ip(),
            'offline_event_id' => app(OfflineReplay::class)->eventId(),
        ]);

        // Auditoria pode ser gravada fora de contexto (ex.: login), então não passa pelo filtro de tenant.
        $this->context->withoutTenancy(fn () => $log->save());

        return $log;
    }

    /**
     * Diferença entre o estado anterior e o atual de um modelo (somente campos alterados).
     *
     * @param  array<string, mixed>  $before
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public static function diff(array $before, Model $after): array
    {
        $old = [];
        $new = [];

        foreach ($after->getChanges() as $key => $value) {
            if ($key === 'updated_at') {
                continue;
            }
            $old[$key] = $before[$key] ?? null;
            $new[$key] = $value;
        }

        return [$old, $new];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function redact(array $values): array
    {
        foreach (self::REDACTED as $field) {
            if (array_key_exists($field, $values)) {
                $values[$field] = '[omitido]';
            }
        }

        return $values;
    }
}
