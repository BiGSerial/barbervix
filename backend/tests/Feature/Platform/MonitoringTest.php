<?php

use App\Console\Commands\MonitoringPrune;
use App\Domain\Monitoring\Heartbeat;
use App\Domain\Monitoring\RequestMeter;
use App\Jobs\WorkerHeartbeat;
use App\Mail\ClientLoginMail;
use App\Mail\MailBrand;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/** 1.40: monitoramento do sistema no Painel BarberVix. */
function monitoringAdmin(): User
{
    $admin = User::create(['name' => 'Equipe BarberVix', 'email' => 'monitor@barbervix.test', 'password' => 'segredo123', 'status' => User::STATUS_ACTIVE]);
    Artisan::call('barbervix:platform-admin', ['email' => 'monitor@barbervix.test']);

    return $admin;
}

it('acompanha o e-mail do pedido ao envio, sem guardar destinatário (M1, M2, M6)', function () {
    ['org' => $org] = makeOrganization('Navalha', 'dono@navalha.test');
    $mail = new ClientLoginMail('Ana', 'Navalha', 'https://navalha.barbervix.com.br/x', MailBrand::forOrganization($org));

    Mail::to('ana.cliente@exemplo.com')->send($mail); // fila "sync" nos testes: pede e envia na hora

    $row = DB::table('mail_deliveries')->where('id', $mail->trackingId)->first();
    expect($row)->not->toBeNull()
        ->and($row->status)->toBe('sent')->and($row->organization_id)->toBe($org->id)->and($row->kind)->toBe('ClientLoginMail')
        ->and($row->attempts)->toBe(1)->and($row->sent_at)->not->toBeNull()->and($row->send_ms)->not->toBeNull()
        ->and(json_encode($row))->not->toContain('ana.cliente');
});

it('registra a desistência da fila sem dado pessoal (M4)', function () {
    $mail = new ClientLoginMail('Ana', 'Navalha', 'https://x.test', MailBrand::platform());
    DB::table('mail_deliveries')->insert(['id' => $mail->trackingId, 'kind' => 'ClientLoginMail', 'mailer' => 'kinghost', 'status' => 'requested', 'requested_at' => now()]);

    $mail->failed(new RuntimeException('KingHost: envio recusado (HTTP 403): remetente ana@exemplo.com não confirmado'));

    $row = DB::table('mail_deliveries')->find($mail->trackingId);
    expect($row->status)->toBe('failed')->and($row->failed_at)->not->toBeNull()->and($row->failure)->toContain('HTTP 403')->not->toContain('ana@exemplo.com');
});

it('aviso de devolução da KingHost: só com o token certo; guarda código e motivo, nunca o destinatário (M3)', function () {
    $id = (string) Str::uuid7();
    DB::table('mail_deliveries')->insert(['id' => $id, 'kind' => 'ClientLoginMail', 'mailer' => 'kinghost', 'status' => 'sent', 'requested_at' => now(), 'sent_at' => now()]);
    $body = ['bounce_description' => 'Caixa cheia de ana@exemplo.com', 'bounce_code' => '5.2.2', 'sender' => 'nao-responda@barbervix.com.br', 'to' => 'ana@exemplo.com', 'subject' => 'Seu acesso', 'x-smtplw' => $id];

    config(['monitoring.kinghost_webhook_token' => null]);
    $this->post('/api/v1/webhooks/kinghost/token-certo-0123456789', $body)->assertNotFound();
    config(['monitoring.kinghost_webhook_token' => 'token-certo-0123456789']);
    $this->post('/api/v1/webhooks/kinghost/token-errado-0123456789', $body)->assertNotFound();
    $this->post('/api/v1/webhooks/kinghost/token-certo-0123456789', $body)->assertOk();
    $this->post('/api/v1/webhooks/kinghost/token-certo-0123456789', ['x-smtplw' => (string) Str::uuid7(), 'bounce_code' => '5.0.0'])->assertOk(); // desconhecido: 200 sem efeito

    $row = DB::table('mail_deliveries')->find($id);
    expect($row->status)->toBe('bounced')->and($row->bounce_code)->toBe('5.2.2')->and($row->bounced_at)->not->toBeNull()
        ->and(json_encode($row))->not->toContain('ana@exemplo.com');
    expect(DB::table('mail_deliveries')->count())->toBe(1);
});

it('mede requisições por minuto, tempo e erros, no total e por barbearia; a tela é só da equipe (M5, M8)', function () {
    $s = agendaScenario();
    $this->actingAs($s['owner']);
    foreach (range(1, 3) as $_) {
        $this->getJson(api($s['org'], '/services'))->assertOk();
    }
    RequestMeter::record(9000, 503, null); // um erro lento, fora de barbearia

    $this->getJson('/api/v1/platform/monitoring')->assertNotFound(); // dono de barbearia não vê

    $admin = monitoringAdmin();
    $data = $this->actingAs($admin)->getJson('/api/v1/platform/monitoring?window=1h')->assertOk()->json('data');
    $this->getJson('/api/v1/platform/monitoring')->assertOk(); // a própria tela não entra na conta

    expect($data['requests']['last_5m']['count'])->toBeGreaterThanOrEqual(4)
        ->and($data['requests']['last_5m']['errors'])->toBe(1)
        ->and($data['requests']['last_5m']['p50_ms'])->not->toBeNull()
        ->and($data['requests']['per_minute'])->toHaveCount(30);
    $mine = collect($data['requests']['by_organization'])->firstWhere('id', $s['org']->id);
    expect($mine['count'])->toBeGreaterThanOrEqual(3)->and($mine['name'])->toBe($s['org']->name);
    expect(RequestMeter::series(1)[0]['count'])->toBe($data['requests']['per_minute'][29]['count']);

    expect($data['server']['database']['total_bytes'])->toBeGreaterThan(0)
        ->and($data['server']['disk']['kind'])->toBe('local')
        ->and($data['services']['queue'])->toHaveKeys(['pending', 'failed_24h', 'failed_total'])
        ->and($data['services']['realtime']['configured'])->toBeFalse()
        ->and($data['emails']['window'])->toBe('1h');
    $this->getJson('/api/v1/platform/monitoring?window=1ano')->assertUnprocessable();
});

it('resume os e-mails da janela: situação, tempos e por barbearia (M6)', function () {
    ['org' => $org] = makeOrganization('Navalha', 'dono@navalha.test');
    $t = now()->subMinutes(30);
    foreach ([['sent', 4, 300], ['sent', 10, 500], ['bounced', 2, 200], ['failed', null, null], ['requested', null, null]] as [$status, $wait, $ms]) {
        DB::table('mail_deliveries')->insert(['id' => (string) Str::uuid7(), 'organization_id' => $org->id, 'kind' => 'ClientLoginMail', 'mailer' => 'kinghost',
            'status' => $status, 'attempts' => 1, 'requested_at' => $t, 'sent_at' => $wait === null ? null : $t->copy()->addSeconds($wait), 'send_ms' => $ms]);
    }
    DB::table('mail_deliveries')->insert(['id' => (string) Str::uuid7(), 'kind' => 'OwnerWelcomeMail', 'mailer' => 'kinghost', 'status' => 'sent', 'requested_at' => now()->subDays(3)]);

    $emails = $this->actingAs(monitoringAdmin())->getJson('/api/v1/platform/monitoring?window=24h')->assertOk()->json('data.emails');

    expect($emails['total'])->toBe(5)
        ->and($emails['by_status'])->toBe(['requested' => 1, 'sent' => 2, 'delivered' => 0, 'bounced' => 1, 'failed' => 1])
        ->and($emails['bounce_rate'])->toBe(0.2)
        ->and($emails['timing']['queue_p50_s'])->toBe(4)
        ->and($emails['timing']['api_p50_ms'])->toBe(300)
        ->and($emails['timing']['delivery_p50_s'])->toBeNull()
        ->and($emails['delivery_confirmation'])->toBeFalse()
        ->and($emails['by_organization'][0])->toMatchArray(['id' => $org->id, 'name' => 'Navalha', 'count' => 5, 'bounced' => 1, 'failed' => 1])
        ->and($emails['recent'])->toHaveCount(5);
});

it('sinal de vida do worker e do agendador; limpeza dos e-mails antigos (M7, M9)', function () {
    expect(Heartbeat::status('worker')['alive'])->toBeFalse();
    dispatch(new WorkerHeartbeat);
    Heartbeat::beat('scheduler');
    expect(Heartbeat::status('worker')['alive'])->toBeTrue()->and(Heartbeat::status('scheduler')['alive'])->toBeTrue();
    $this->travel(4)->minutes();
    expect(Heartbeat::status('worker')['alive'])->toBeFalse();

    DB::table('mail_deliveries')->insert([
        ['id' => (string) Str::uuid7(), 'kind' => 'A', 'mailer' => 'kinghost', 'status' => 'sent', 'requested_at' => now()->subDays(91)],
        ['id' => (string) Str::uuid7(), 'kind' => 'B', 'mailer' => 'kinghost', 'status' => 'sent', 'requested_at' => now()->subDays(10)],
    ]);
    Artisan::call(MonitoringPrune::class);
    expect(DB::table('mail_deliveries')->pluck('kind')->all())->toBe(['B']);
});
