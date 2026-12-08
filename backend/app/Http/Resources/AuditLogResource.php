<?php

namespace App\Http\Resources;

use App\Domain\Audit\AuditCatalog;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin AuditLog */
final class AuditLogResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'action' => $this->action,
            'title' => AuditCatalog::title($this->action),
            'changes' => AuditCatalog::changes($this->old_values, $this->new_values),
            'entity' => $this->auditable_type ? ['type' => $this->auditable_type, 'id' => $this->auditable_id] : null,
            'unit_id' => $this->unit_id,
            'actor' => $this->actor ? ['id' => $this->actor->id, 'name' => $this->actor->name] : null,
            'old_values' => $this->old_values,
            'new_values' => $this->new_values,
            'request_id' => $this->request_id,
            'offline' => $this->offline_event_id !== null,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
