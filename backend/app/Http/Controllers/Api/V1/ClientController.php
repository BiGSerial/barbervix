<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Agenda\SaveClient;
use App\Actions\Clients\SaveClientPhoto;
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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\File;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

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

    /** Foto do cliente para o painel (1.35, CF1–CF6): exige o consentimento marcado no pedido. */
    public function storePhoto(Request $request, string $client, SaveClientPhoto $photos): ClientResource
    {
        $this->authorizePermission(Permission::ClientsManage);
        $request->validate([
            'consent' => ['accepted'],
            'photo' => ['required', File::types(['png', 'jpg', 'jpeg', 'webp'])->max(5 * 1024),
                'dimensions:min_width=128,min_height=128,max_width=6000,max_height=6000'],
        ], [
            'consent.accepted' => 'Marque que o cliente autorizou mostrar a foto no painel.',
            'photo.dimensions' => 'A foto precisa ter entre 128 e 6000 pixels de lado.',
        ]);
        /** @var UploadedFile $file */
        $file = $request->file('photo');
        /** @var User $user */
        $user = $request->user();

        return new ClientResource($photos->store(Client::query()->findOrFail($client), $file, $user));
    }

    public function destroyPhoto(Request $request, string $client, SaveClientPhoto $photos): ClientResource
    {
        $this->authorizePermission(Permission::ClientsManage);
        /** @var User $user */
        $user = $request->user();

        return new ClientResource($photos->remove(Client::query()->findOrFail($client), $user));
    }

    public function photo(string $client): Response
    {
        $this->authorizePermission(Permission::ClientsView);

        return self::servePhoto(Client::query()->findOrFail($client));
    }

    public static function servePhoto(Client $client): Response
    {
        if ($client->photo_path === null || $client->photo_consent_at === null || ! Storage::disk(SaveClientPhoto::DISK)->exists($client->photo_path)) {
            throw new NotFoundHttpException;
        }

        return Storage::disk(SaveClientPhoto::DISK)->response($client->photo_path, 'foto.jpg', [
            'Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=86400', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function actor(Request $request): string
    {
        /** @var User $user */
        $user = $request->user();

        return $user->id;
    }
}
