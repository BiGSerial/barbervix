<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Displays\ManagePromotions;
use App\Domain\Access\Permission;
use App\Http\Controllers\Controller;
use App\Models\DisplayPromotion;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Promoções do painel da TV (1.35). */
final class DisplayPromotionController extends Controller
{
    private const SITUATION = ['showing' => 'Passando na TV', 'scheduled' => 'Agendada', 'ended' => 'Encerrada', 'paused' => 'Pausada'];

    public function __construct(private readonly ManagePromotions $promotions, private readonly TenantContext $context) {}

    public function index(): JsonResponse
    {
        $this->authorizePermission(Permission::DisplaysManage);
        $units = $this->context->accessibleUnitIds();
        $list = DisplayPromotion::query()->with('unit')
            ->when($units !== null, fn ($q) => $q->whereIn('unit_id', $units ?? []))
            ->orderBy('position')->orderBy('created_at')->get();

        return response()->json(['data' => $list->map(fn ($p) => $this->present($p))->values(), 'meta' => [
            'allowed_actions' => ['create'],
            'all_units' => $units === null,
            'max_active' => DisplayPromotion::MAX_ACTIVE,
            'slide_seconds' => DisplayPromotion::SLIDE_SECONDS,
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizePermission(Permission::DisplaysManage);
        $promo = $this->promotions->save(null, $this->validated($request, true), $this->user($request));

        return response()->json(['data' => $this->present($promo->load('unit'))], 201);
    }

    public function update(Request $request, string $promotion): JsonResponse
    {
        $promo = $this->promotions->find($promotion);

        return response()->json(['data' => $this->present($this->promotions->save($promo, $this->validated($request, false), $this->user($request))->load('unit'))]);
    }

    public function destroy(string $promotion): Response
    {
        $this->promotions->delete($this->promotions->find($promotion));

        return response()->noContent();
    }

    public function storeImage(Request $request, string $promotion): JsonResponse
    {
        $promo = $this->promotions->find($promotion);
        $request->validate([
            // SVG fica de fora: pode carregar script.
            'image' => ['required', File::types(['png', 'jpg', 'jpeg', 'webp'])->max(8 * 1024),
                'dimensions:min_width=320,min_height=200,max_width=8000,max_height=8000'],
        ], ['image.dimensions' => 'A imagem precisa ter pelo menos 320 × 200 pixels.']);
        /** @var UploadedFile $file */
        $file = $request->file('image');

        return response()->json(['data' => $this->present($this->promotions->storeImage($promo, $file)->load('unit'))]);
    }

    public function destroyImage(string $promotion): JsonResponse
    {
        return response()->json(['data' => $this->present($this->promotions->removeImage($this->promotions->find($promotion))->load('unit'))]);
    }

    public function image(string $promotion): Response
    {
        return self::serve($this->promotions->find($promotion));
    }

    /** Arquivo regravado como JPEG; tipo fixo e sem adivinhação pelo navegador. */
    public static function serve(DisplayPromotion $promo): Response
    {
        if ($promo->image_path === null || ! Storage::disk(ManagePromotions::DISK)->exists($promo->image_path)) {
            throw new NotFoundHttpException;
        }

        return Storage::disk(ManagePromotions::DISK)->response($promo->image_path, 'promocao.jpg', [
            'Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=86400', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'unit_id' => [$creating ? 'present' : 'sometimes', 'nullable', 'uuid'],
            'title' => [$req, 'string', 'min:2', 'max:60'],
            'body' => ['sometimes', 'nullable', 'string', 'max:160'],
            'highlight' => ['sometimes', 'nullable', 'string', 'max:30'],
            'starts_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'ends_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'position' => ['sometimes', 'integer', 'between:0,999'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
        ], [], ['title' => 'título', 'body' => 'texto', 'highlight' => 'destaque', 'ends_on' => 'fim']);
    }

    /** @return array<string, mixed> */
    private function present(DisplayPromotion $p): array
    {
        $tz = $p->unit !== null ? $p->unit->timezone : 'America/Sao_Paulo';
        $situation = $p->situation(CarbonImmutable::now($tz));
        $fmt = fn ($d) => $d?->format('d/m/Y');

        return [
            'id' => $p->id,
            'unit' => $p->unit ? ['id' => $p->unit->id, 'name' => $p->unit->name] : null,
            'title' => $p->title, 'body' => $p->body, 'highlight' => $p->highlight,
            'starts_on' => $p->starts_on?->toDateString(), 'ends_on' => $p->ends_on?->toDateString(),
            'period_label' => match (true) {
                $p->starts_on !== null && $p->ends_on !== null => 'de '.$fmt($p->starts_on).' a '.$fmt($p->ends_on),
                $p->starts_on !== null => 'a partir de '.$fmt($p->starts_on),
                $p->ends_on !== null => 'até '.$fmt($p->ends_on),
                default => 'sem data para acabar',
            },
            'position' => $p->position, 'status' => $p->status,
            'situation' => $situation, 'situation_label' => self::SITUATION[$situation],
            'has_image' => $p->image_path !== null,
            'image_version' => $p->image_updated_at?->getTimestamp(),
            'allowed_actions' => ['update', 'delete'],
        ];
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
