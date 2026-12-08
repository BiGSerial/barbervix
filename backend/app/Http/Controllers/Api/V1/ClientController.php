<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Agenda\SaveClient;
use App\Domain\Access\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\ClientRequest;
use App\Http\Resources\AppointmentResource;
use App\Http\Resources\ClientResource;
use App\Models\Appointment;
use App\Models\Client;
use App\Models\User;
use App\Support\Contact\Phone;
use App\Support\Security\BlindIndex;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class ClientController extends Controller
{
    public function __construct(private readonly SaveClient $save) {}

    public function index(Request $request, BlindIndex $index, TenantContext $context): AnonymousResourceCollection
    {
        $this->authorizePermission(Permission::ClientsView);
        $request->validate(['q' => ['nullable', 'string', 'max:120']]);
        $search = $request->string('q')->trim()->value();
        $phone = $search === '' ? null : Phone::normalize($search);

        $clients = Client::query()
            ->when($search !== '', function ($query) use ($search, $phone, $index) {
                // Nome por trecho; telefone e e-mail só por igualdade no índice cego (regra C4).
                $query->where(function ($q) use ($search, $phone, $index) {
                    $q->where('name', 'ilike', '%'.addcslashes($search, '%_\\').'%');
                    if ($phone !== null) {
                        $q->orWhere('phone_hash', $index->phone($phone));
                    }
                    if (str_contains($search, '@')) {
                        $q->orWhere('email_hash', $index->email($search));
                    }
                });
            })
            ->orderByRaw('lower(name)')
            ->paginate(30);

        return ClientResource::collection($clients)->additional(['meta' => [
            'allowed_actions' => $context->can(Permission::ClientsManage) ? ['create'] : [],
        ]]);
    }

    public function show(string $client, TenantContext $context): ClientResource
    {
        $this->authorizePermission(Permission::ClientsView);
        $model = Client::query()->findOrFail($client);
        $accessible = $context->accessibleUnitIds();
        $recent = Appointment::query()->with(['unit', 'professional', 'client', 'items', 'visit'])
            ->where('client_id', $model->id)
            ->when($accessible !== null, fn ($q) => $q->whereIn('unit_id', $accessible ?? []))
            ->orderByDesc('starts_at')->limit(10)->get();

        return (new ClientResource($model))->additional(['meta' => [
            'recent_appointments' => AppointmentResource::collection($recent),
        ]]);
    }

    public function store(ClientRequest $request): JsonResponse
    {
        $this->authorizePermission(Permission::ClientsManage);

        return (new ClientResource($this->save->handle($request->validated(), null, $this->actor($request))))
            ->response()->setStatusCode(201);
    }

    public function update(ClientRequest $request, string $client): ClientResource
    {
        $this->authorizePermission(Permission::ClientsManage);

        return new ClientResource($this->save->handle($request->validated(), Client::query()->findOrFail($client), $this->actor($request)));
    }

    private function actor(Request $request): string
    {
        /** @var User $user */
        $user = $request->user();

        return $user->id;
    }
}
