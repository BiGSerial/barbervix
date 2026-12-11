<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Promoção que o painel da TV alterna quando não há chamada (1.35). Sem dado pessoal.
 *
 * @property string $id
 * @property string $organization_id
 * @property string|null $unit_id
 * @property string $title
 * @property string|null $body
 * @property string|null $highlight
 * @property string|null $image_path
 * @property Carbon|null $image_updated_at
 * @property Carbon|null $starts_on
 * @property Carbon|null $ends_on
 * @property int $position
 * @property string $status
 * @property string|null $created_by
 * @property-read Unit|null $unit
 */
class DisplayPromotion extends Model
{
    use BelongsToOrganization, HasUuids;

    public const MAX_ACTIVE = 12;

    public const SLIDE_SECONDS = 10;

    protected $fillable = ['unit_id', 'title', 'body', 'highlight', 'starts_on', 'ends_on', 'position', 'status', 'created_by'];

    protected $attributes = ['status' => 'active', 'position' => 0];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'image_updated_at' => 'datetime', 'position' => 'integer'];
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /**
     * Ativas, dentro do período (no dia da unidade) e da unidade ou de todas.
     *
     * @param  Builder<self>  $query
     */
    public function scopeShowingOn(Builder $query, Unit $unit, CarbonImmutable $now): void
    {
        $today = $now->setTimezone($unit->timezone)->toDateString();
        $query->where('status', 'active')
            ->where(fn (Builder $q) => $q->whereNull('unit_id')->orWhere('unit_id', $unit->id))
            ->where(fn (Builder $q) => $q->whereNull('starts_on')->orWhere('starts_on', '<=', $today))
            ->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $today))
            ->orderBy('position')->orderBy('created_at');
    }

    /** Situação em palavras para a gerência. */
    public function situation(CarbonImmutable $today): string
    {
        $date = $today->toDateString();

        return match (true) {
            $this->status !== 'active' => 'paused',
            $this->starts_on !== null && $this->starts_on->toDateString() > $date => 'scheduled',
            $this->ends_on !== null && $this->ends_on->toDateString() < $date => 'ended',
            default => 'showing',
        };
    }
}
