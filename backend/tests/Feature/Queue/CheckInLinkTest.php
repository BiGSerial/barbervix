<?php

use App\Domain\Queue\CheckInLink;
use App\Models\AuditLog;

function linkFor(array $s, string $appointment): string
{
    return test()->getJson(api($s['org'], "/appointments/{$appointment}/check-in-link"))->assertOk()->json('data.path');
}

it('mostra só o necessário e faz check-in dentro do raio', function () {
    $s = agendaScenario();
    $this->patchJson(api($s['org'], "/units/{$s['unit']->id}"), ['latitude' => -20.3194, 'longitude' => -40.3378, 'checkin_radius_m' => 150])->assertOk();
    $id = book($s['org'], $s, '10:00', [$s['corte']])->json('data.id');
    $token = substr(linkFor($s, $id), 3);
    auth()->forgetGuards();

    $this->getJson("/api/v1/public/check-in/{$token}")->assertOk()
        ->assertJsonPath('data.first_name', 'Carlos')->assertJsonPath('data.state', 'open')
        ->assertJsonMissingPath('data.phone')
        // 1.36: o cliente vê com quem e o quê; foto do profissional só se liberada para a TV
        ->assertJsonPath('data.professional.name', 'João S.')->assertJsonPath('data.professional.photo_url', null)
        ->assertJsonPath('data.services.0.name', 'Corte')->assertJsonPath('data.estimated_total_label', 'R$ 45,00')
        ->assertJsonPath('data.queue', null);

    // ~1 km de distância
    $this->postJson("/api/v1/public/check-in/{$token}", ['latitude' => -20.3104, 'longitude' => -40.3378, 'accuracy' => 20])
        ->assertStatus(422)->assertJsonPath('error.code', 'out_of_range');
    $this->postJson("/api/v1/public/check-in/{$token}", ['latitude' => -20.3194, 'longitude' => -40.3378, 'accuracy' => 500])
        ->assertStatus(422)->assertJsonPath('error.code', 'low_accuracy');
    $this->postJson("/api/v1/public/check-in/{$token}", ['latitude' => -20.3200, 'longitude' => -40.3380, 'accuracy' => 30])
        ->assertOk()->assertJsonPath('data.state', 'checked_in')
        ->assertJsonPath('data.queue.status', 'waiting')->assertJsonPath('data.queue.ahead', 0);

    $log = inOrg($s['org'], fn () => AuditLog::query()->where('action', 'visit.checked_in')->firstOrFail());
    expect(json_encode($log->new_values))->not->toContain('-20.')->and($log->new_values['method'])->toBe('Link do cliente');
});

it('recusa link adulterado ou vencido', function () {
    $s = agendaScenario();
    $id = book($s['org'], $s, '10:00', [$s['corte']])->json('data.id');
    $token = substr(linkFor($s, $id), 3);
    [$payload, $sig] = explode('.', $token);

    $this->getJson('/api/v1/public/check-in/'.$payload.'.'.strrev($sig))->assertNotFound()->assertJsonPath('error.code', 'invalid_link');
    expect(CheckInLink::verify($token, now()->addDays(2)->getTimestamp()))->toBeNull();
});

it('unidade sem localização: check-in só na recepção', function () {
    $s = agendaScenario();
    $id = book($s['org'], $s, '10:00', [$s['corte']])->json('data.id');
    $token = substr(linkFor($s, $id), 3);

    $this->getJson("/api/v1/public/check-in/{$token}")->assertJsonPath('data.state', 'reception_only');
    $this->postJson("/api/v1/public/check-in/{$token}", ['latitude' => 0, 'longitude' => 0, 'accuracy' => 10])
        ->assertStatus(409)->assertJsonPath('error.code', 'checkin_by_link_unavailable');
});
