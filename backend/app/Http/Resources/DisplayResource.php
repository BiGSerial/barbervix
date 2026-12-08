<?php

namespace App\Http\Resources;

use App\Models\Display;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Display */
final class DisplayResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $tz = $this->unit->timezone;
        $pairing = $this->pairing_expires_at !== null && $this->pairing_expires_at->isFuture();
        $connection = match (true) {
            $this->status !== 'active' => 'inactive',
            $this->token_hash !== null => 'paired',
            $pairing => 'pairing',
            default => 'unpaired',
        };

        return [
            'id' => $this->id,
            'unit' => ['id' => $this->unit->id, 'name' => $this->unit->name],
            'name' => $this->name,
            'sectors' => $this->sectors ?? [],
            'show_professional' => $this->show_professional,
            'sound' => $this->sound,
            'highlight_sec' => $this->highlight_sec,
            'history_count' => $this->history_count,
            'layout' => $this->layout,
            'status' => $this->status,
            'connection' => $connection,
            'connection_label' => ['inactive' => 'Desativada', 'paired' => 'Conectada', 'pairing' => 'Aguardando a TV', 'unpaired' => 'Sem TV conectada'][$connection],
            'last_seen_label' => $this->last_seen_at && $connection === 'paired'
                ? 'Vista às '.CarbonImmutable::instance($this->last_seen_at)->setTimezone($tz)->format('d/m H:i') : null,
            'allowed_actions' => match ($connection) {
                'inactive' => ['update'],
                'paired' => ['update', 'pair', 'disconnect'],
                default => ['update', 'pair'],
            },
        ];
    }
}
