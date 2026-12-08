<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Access\Permission;
use App\Domain\Audit\AuditCatalog;
use App\Http\Controllers\Controller;
use App\Http\Resources\AuditLogResource;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

final class AuditLogController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorizePermission(Permission::AuditView);

        $filters = $request->validate([
            'action' => ['nullable', 'string', 'max:80'],
            'category' => ['nullable', Rule::in(array_keys(AuditCatalog::CATEGORIES))],
            'entity_type' => ['nullable', 'string', 'max:60'],
            'entity_id' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $logs = AuditLog::query()
            ->with('actor')
            ->when($filters['action'] ?? null, fn ($q, $v) => $q->where('action', 'like', addcslashes($v, '%_\\').'%'))
            ->when($filters['category'] ?? null, function ($q, $category) {
                $q->where(function ($q) use ($category) {
                    foreach (AuditCatalog::prefixesFor($category) ?? [] as $prefix) {
                        $q->orWhere('action', 'like', $prefix.'%');
                    }
                });
            })
            ->when($filters['entity_type'] ?? null, fn ($q, $v) => $q->where('auditable_type', $v))
            ->when($filters['entity_id'] ?? null, fn ($q, $v) => $q->where('auditable_id', $v))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->where('created_at', '<=', $v))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(50);

        return AuditLogResource::collection($logs)->additional(['meta' => [
            'categories' => array_map(
                fn (string $key, array $def) => ['key' => $key, 'label' => $def[0]],
                array_keys(AuditCatalog::CATEGORIES),
                AuditCatalog::CATEGORIES,
            ),
        ]]);
    }
}
