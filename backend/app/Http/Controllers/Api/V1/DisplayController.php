<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Displays\ManageDisplay;
use App\Domain\Access\Permission;
use App\Domain\Units\UnitOptions;
use App\Http\Controllers\Controller;
use App\Http\Requests\DisplayRequest;
use App\Http\Resources\DisplayResource;
use App\Models\Display;
use App\Models\Station;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Telas do painel da TV (configuração pela gerência). */
final class DisplayController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    public function index(): AnonymousResourceCollection
    {
        $this->authorizePermission(Permission::DisplaysManage);
        $units = $this->context->accessibleUnitIds();
        $displays = Display::query()->with('unit')->when($units !== null, fn ($q) => $q->whereIn('unit_id', $units))
            ->orderBy('name')->get();
        $sectors = Station::query()->when($units !== null, fn ($q) => $q->whereIn('unit_id', $units))
            ->whereNotNull('sector')->where('status', 'active')->get(['unit_id', 'sector'])
            ->groupBy('unit_id')->map(fn ($rows) => $rows->pluck('sector')->unique()->sort()->values());

        return DisplayResource::collection($displays)->additional(['meta' => [
            'sectors_by_unit' => $sectors,
            'panel_name_formats' => UnitOptions::forForm()['panel_name_formats'],
            'allowed_actions' => ['create'],
        ]]);
    }

    public function store(DisplayRequest $request, ManageDisplay $manage): JsonResponse
    {
        /** @var array{unit_id: string, name: string, sectors?: list<string>|null, show_professional?: bool, sound?: bool, highlight_sec?: int, history_count?: int} $data */
        $data = $request->validated();
        $unit = $this->context->accessibleUnit($data['unit_id']) ?? throw new NotFoundHttpException;
        unset($data['unit_id']);

        return (new DisplayResource($manage->save(null, $data, $unit)->load('unit')))->response()->setStatusCode(201);
    }

    public function update(DisplayRequest $request, string $display, ManageDisplay $manage): DisplayResource
    {
        /** @var array{name?: string, sectors?: list<string>|null, show_professional?: bool, sound?: bool, highlight_sec?: int, history_count?: int, status?: string} $data */
        $data = $request->validated();

        return new DisplayResource($manage->save($this->find($display), $data)->load('unit'));
    }

    public function pairing(string $display, ManageDisplay $manage): JsonResponse
    {
        $this->authorizePermission(Permission::DisplaysManage);
        $model = $this->find($display);
        $pairing = $manage->startPairing($model);

        return response()->json(['data' => [
            'code' => $pairing['code'],
            'expires_at' => $pairing['expires_at']->toIso8601String(),
            'expires_in_sec' => (int) now()->diffInSeconds($pairing['expires_at']),
            'display' => (new DisplayResource($model->refresh()->load('unit')))->toArray(request()),
        ]]);
    }

    public function disconnect(string $display, ManageDisplay $manage): DisplayResource
    {
        $this->authorizePermission(Permission::DisplaysManage);

        return new DisplayResource($manage->disconnect($this->find($display))->load('unit'));
    }

    private function find(string $id): Display
    {
        $display = Display::query()->with('unit')->find($id);
        if ($display === null || ! $this->context->canAccessUnit($display->unit)) {
            throw new NotFoundHttpException;
        }

        return $display;
    }
}
