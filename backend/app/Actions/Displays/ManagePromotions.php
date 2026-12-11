<?php

namespace App\Actions\Displays;

use App\Audit\AuditLogger;
use App\Domain\Access\Permission;
use App\Exceptions\BusinessRuleException;
use App\Models\DisplayPromotion;
use App\Models\Unit;
use App\Models\User;
use App\Support\Images\ImageSanitizer;
use App\Support\Realtime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Promoções do painel da TV (1.35, regras PR1–PR6 em docs/etapa-1/1.35-painel-tv-animado.md).
 * Sem dado pessoal; a imagem é sempre regravada (ImageSanitizer).
 */
final class ManagePromotions
{
    public const DISK = 'local';

    public const IMAGE_WIDTH = 1600;

    public const IMAGE_HEIGHT = 1000;

    public function __construct(private readonly TenantContext $context, private readonly AuditLogger $audit) {}

    /** Encontra uma promoção visível para quem gerencia (PR2: unidade fora do acesso = 404). */
    public function find(string $id): DisplayPromotion
    {
        $this->authorize();
        $promo = DisplayPromotion::query()->find($id);
        if ($promo === null || ! $this->reachable($promo->unit_id)) {
            throw new NotFoundHttpException;
        }

        return $promo;
    }

    /** @param  array{unit_id?: string|null, title?: string, body?: string|null, highlight?: string|null, starts_on?: string|null, ends_on?: string|null, position?: int, status?: string}  $data */
    public function save(?DisplayPromotion $promo, array $data, User $actor): DisplayPromotion
    {
        $this->authorize();
        if (array_key_exists('unit_id', $data)) {
            $this->checkUnit($data['unit_id']);
        }
        $start = array_key_exists('starts_on', $data) ? $data['starts_on'] : $promo?->starts_on?->toDateString();
        $end = array_key_exists('ends_on', $data) ? $data['ends_on'] : $promo?->ends_on?->toDateString();
        if ($start !== null && $end !== null && $end < $start) {
            throw new BusinessRuleException('validation_failed', 'O fim precisa ser no mesmo dia ou depois do início.', 422, ['ends_on' => ['O fim precisa ser no mesmo dia ou depois do início.']]);
        }

        return DB::transaction(function () use ($promo, $data, $actor) {
            $becomesActive = ($data['status'] ?? $promo->status ?? 'active') === 'active' && ($promo === null || $promo->status !== 'active');
            if ($becomesActive) {
                // Duas ativações ao mesmo tempo não passam do limite (trava até o fim da transação).
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['display_promotions:'.$this->context->organizationId()]);
            }
            if ($becomesActive && DisplayPromotion::query()->where('status', 'active')->count() >= DisplayPromotion::MAX_ACTIVE) {
                throw new BusinessRuleException('too_many_promotions', 'Já há '.DisplayPromotion::MAX_ACTIVE.' promoções ativas. Pause uma antes de ativar outra.', 422);
            }
            $old = $promo?->only(['unit_id', 'title', 'body', 'highlight', 'starts_on', 'ends_on', 'position', 'status']);
            $previousUnit = $promo?->unit_id;
            $model = $promo ?? new DisplayPromotion(['created_by' => $actor->id]);
            $model->fill($data)->save();
            $this->audit->record($promo === null ? 'display_promotion.created' : 'display_promotion.updated', $model, $old,
                $model->only(['unit_id', 'title', 'body', 'highlight', 'starts_on', 'ends_on', 'position', 'status']), $model->unit_id);
            $this->notify($model->unit_id);
            if ($promo !== null && $previousUnit !== $model->unit_id) {
                $this->notify($previousUnit);
            }

            return $model->refresh();
        });
    }

    public function storeImage(DisplayPromotion $promo, UploadedFile $file): DisplayPromotion
    {
        $this->authorize();
        $jpeg = ImageSanitizer::fit($file, self::IMAGE_WIDTH, self::IMAGE_HEIGHT);
        $path = "promotions/{$promo->organization_id}/".Str::uuid7().'.jpg';
        Storage::disk(self::DISK)->put($path, $jpeg);
        try {
            return $this->replaceImage($promo, $path);
        } catch (\Throwable $e) {
            Storage::disk(self::DISK)->delete($path);
            throw $e;
        }
    }

    public function removeImage(DisplayPromotion $promo): DisplayPromotion
    {
        $this->authorize();

        return $this->replaceImage($promo, null);
    }

    public function delete(DisplayPromotion $promo): void
    {
        $this->authorize();
        $path = DB::transaction(function () use ($promo) {
            $locked = DisplayPromotion::query()->lockForUpdate()->findOrFail($promo->id);
            $this->audit->record('display_promotion.deleted', $locked, $locked->only(['unit_id', 'title', 'status']), null, $locked->unit_id);
            $locked->delete();
            $this->notify($locked->unit_id);

            return $locked->image_path;
        });
        if ($path !== null) {
            DB::afterCommit(fn () => Storage::disk(self::DISK)->delete($path));
        }
    }

    private function replaceImage(DisplayPromotion $promo, ?string $path): DisplayPromotion
    {
        $old = null;
        $fresh = DB::transaction(function () use ($promo, $path, &$old) {
            $locked = DisplayPromotion::query()->lockForUpdate()->findOrFail($promo->id);
            $old = $locked->image_path;
            $locked->forceFill(['image_path' => $path, 'image_updated_at' => $path === null ? null : now()])->save();
            $this->audit->record($path === null ? 'display_promotion.image_removed' : 'display_promotion.image_changed', $locked, null, null, $locked->unit_id);
            $this->notify($locked->unit_id);

            return $locked;
        });
        if ($old !== null) {
            Storage::disk(self::DISK)->delete($old);
        }

        return $fresh;
    }

    private function authorize(): void
    {
        if (! $this->context->can(Permission::DisplaysManage)) {
            throw new BusinessRuleException('forbidden', 'Você não tem permissão para esta ação.', 403);
        }
    }

    private function reachable(?string $unitId): bool
    {
        $units = $this->context->accessibleUnitIds();

        return $units === null || ($unitId !== null && in_array($unitId, $units, true));
    }

    /** PR2: "todas as unidades" só para quem acessa todas; unidade específica precisa estar no acesso. */
    private function checkUnit(?string $unitId): void
    {
        if ($unitId === null) {
            if ($this->context->accessibleUnitIds() !== null) {
                throw new BusinessRuleException('validation_failed', 'Escolha uma das suas unidades.', 422, ['unit_id' => ['Escolha uma das suas unidades.']]);
            }

            return;
        }
        if ($this->context->accessibleUnit($unitId) === null) {
            throw new BusinessRuleException('validation_failed', 'Unidade não encontrada.', 422, ['unit_id' => ['Unidade não encontrada.']]);
        }
    }

    /** Avisa as TVs (sem dado no evento: a TV busca o estado de novo). */
    private function notify(?string $unitId): void
    {
        $ids = $unitId !== null ? [$unitId] : Unit::query()->where('status', 'active')->pluck('id')->all();
        foreach ($ids as $id) {
            Realtime::changed((string) $id, 'queue');
        }
    }
}
