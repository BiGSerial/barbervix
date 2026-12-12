<?php

use App\Mail\MailBrand;
use App\Mail\TestMail;
use App\Mail\Transport\FailOnPermanentMailFailure;
use App\Mail\Transport\KingHostPermanentFailure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mailer\Exception\TransportException;

/*
 * KingHost (API "SMTP Transacional"): nenhuma chamada real; tudo por Http::fake.
 */

const KH_URL = 'https://api.smtplw.com.br/v1';
const KH_TOKEN = 'token-de-teste';

beforeEach(function () {
    Http::preventStrayRequests();
    config([
        'mail.default' => 'kinghost',
        'mail.from' => ['address' => 'nao-responda@barbervix.com.br', 'name' => 'BarberVix'],
        'services.kinghost_smtp' => ['token' => KH_TOKEN, 'url' => KH_URL, 'timeout' => 15],
    ]);
});

/** @return array<string, mixed> */
function khError(string $detail): array
{
    return ['errors' => [['detail' => $detail]]];
}

it('envia texto puro com o payload e o token esperados', function () {
    Http::fake([KH_URL.'/messages' => Http::response(['id' => 'msg-123'], 201)]);
    Log::spy();

    Mail::raw('Olá, teste', fn ($m) => $m->to('pessoa@exemplo.com')->subject('Assunto'));

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === KH_URL.'/messages'
        && $request->header('x-auth-token') === [KH_TOKEN]
        && $request->hasHeader('Accept', 'application/json')
        && $request->data() === [
            'from' => 'nao-responda@barbervix.com.br',
            'to' => ['pessoa@exemplo.com'],
            'subject' => 'Assunto',
            'body' => 'Olá, teste',
            'headers' => ['Content-Type' => 'text/plain; charset=UTF-8'],
        ]);
    Log::shouldHaveReceived('info')->with('E-mail aceito pela KingHost.', ['kinghost_message_id' => 'msg-123'])->once();
});

it('envia o HTML quando houver, com Content-Type text/html e vários destinatários', function () {
    Http::fake([KH_URL.'/messages' => Http::response([], 201)]);

    Mail::html('<p>Oi</p>', fn ($m) => $m->to(['a@exemplo.com', 'b@exemplo.com'])->subject('HTML'));

    Http::assertSent(fn (Request $request) => $request['to'] === ['a@exemplo.com', 'b@exemplo.com']
        && $request['body'] === '<p>Oi</p>'
        && $request['headers'] === ['Content-Type' => 'text/html; charset=UTF-8']
        && ! str_contains($request['body'], '\\'));
});

it('não escapa aspas nem barras do corpo (sem addslashes)', function () {
    Http::fake([KH_URL.'/messages' => Http::response([], 201)]);

    Mail::raw("Ele disse \"oi\" e C:\\pasta 'x'", fn ($m) => $m->to('p@exemplo.com')->subject('Aspas'));

    Http::assertSent(fn (Request $request) => $request['body'] === "Ele disse \"oi\" e C:\\pasta 'x'");
});

it('recusa 4xx como falha definitiva, com status e detalhe, sem tentar de novo', function (int $status) {
    Http::fake([KH_URL.'/messages' => Http::response(khError('Motivo do erro'), $status)]);

    expect(fn () => Mail::raw('x', fn ($m) => $m->to('p@exemplo.com')->subject('s')))
        ->toThrow(KingHostPermanentFailure::class, "KingHost: envio recusado (HTTP {$status}): Motivo do erro");

    Http::assertSentCount(1);
})->with([401, 403, 413, 415]);

it('não põe o token nem o e-mail ecoado pela API na mensagem de erro', function () {
    Http::fake([KH_URL.'/messages' => Http::response(khError('Destinatário pessoa@exemplo.com inválido'), 422)]);

    try {
        Mail::raw('x', fn ($m) => $m->to('pessoa@exemplo.com')->subject('s'));
        $this->fail('Deveria ter lançado exceção.');
    } catch (KingHostPermanentFailure $e) {
        expect($e->getMessage())->not->toContain('pessoa@exemplo.com')->not->toContain(KH_TOKEN)->toContain('[email]');
    }
});

it('trata 5xx como falha temporária (a fila pode tentar de novo)', function () {
    Http::fake([KH_URL.'/messages' => Http::response(khError('Indisponível'), 503)]);

    expect(fn () => Mail::raw('x', fn ($m) => $m->to('p@exemplo.com')->subject('s')))
        ->toThrow(fn (TransportException $e) => expect($e)->not->toBeInstanceOf(KingHostPermanentFailure::class)
            ->and($e->getMessage())->toContain('HTTP 503'));
});

it('trata tempo esgotado como falha temporária', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

    expect(fn () => Mail::raw('x', fn ($m) => $m->to('p@exemplo.com')->subject('s')))
        ->toThrow(fn (TransportException $e) => expect($e)->not->toBeInstanceOf(KingHostPermanentFailure::class)
            ->and($e->getMessage())->toContain('sem resposta da API'));
});

it('recusa CC, BCC e anexo antes de chamar a API', function (Closure $build, string $erro) {
    Http::fake();

    expect(fn () => Mail::raw('x', fn ($m) => $build($m->to('p@exemplo.com')->subject('s'))))
        ->toThrow(KingHostPermanentFailure::class, $erro);

    Http::assertNothingSent();
})->with([
    'cc' => [fn ($m) => $m->cc('c@exemplo.com'), 'cópia (CC)'],
    'bcc' => [fn ($m) => $m->bcc('o@exemplo.com'), 'cópia oculta (BCC)'],
    'anexo' => [fn ($m) => $m->attachData('conteudo', 'a.txt'), 'anexos'],
]);

it('falha sem token configurado, sem chamar a API', function () {
    config(['services.kinghost_smtp.token' => null]);
    Http::fake();

    expect(fn () => Mail::raw('x', fn ($m) => $m->to('p@exemplo.com')->subject('s')))
        ->toThrow(KingHostPermanentFailure::class, 'KINGHOST_SMTP_TOKEN');
    Http::assertNothingSent();
});

it('na fila: 4xx marca o envio como falho na hora; 5xx deixa para nova tentativa', function (int $status, bool $falhaNaHora) {
    Http::fake([KH_URL.'/messages' => Http::response(khError('x'), $status)]);
    $job = (new SendQueuedMailable((new TestMail)->to('p@exemplo.com')))->withFakeQueueInteractions();

    expect($job->tries)->toBe(3);
    $middleware = collect((new TestMail)->middleware())->first(fn ($m) => $m instanceof FailOnPermanentMailFailure);
    expect($middleware)->not->toBeNull();

    expect(fn () => $middleware->handle($job, fn ($j) => $j->handle(app('mail.manager'))))->toThrow(TransportException::class);

    $falhaNaHora ? $job->assertFailed() : $job->assertNotFailed();
    Http::assertSentCount(1);
})->with([
    '401' => [401, true],
    '413' => [413, true],
    '500' => [500, false],
]);

it('e-mail da fila serializa e, com logo da barbearia, sai sem imagem embutida', function () {
    config(['queue.default' => 'sync']);
    Storage::fake('local');
    Storage::disk('local')->put('logos/x.png', 'png-bytes');
    Http::fake([KH_URL.'/messages' => Http::response([], 201)]);

    Mail::to('p@exemplo.com')->send(new TestMail(new MailBrand('Barbearia Centro', '#111111', '#ffffff', 'logos/x.png', false)));

    Http::assertSent(fn (Request $request) => str_contains($request['body'], 'Barbearia Centro')
        && ! str_contains($request['body'], 'cid:'));
});

it('1.40: manda o id de acompanhamento no cabeçalho x-smtplw (volta no aviso de devolução)', function () {
    Http::fake([KH_URL.'/messages' => Http::response(['id' => 77], 201)]);
    $mail = new TestMail;

    Mail::to('p@exemplo.com')->sendNow($mail);

    Http::assertSent(fn (Request $request) => ($request['headers']['x-smtplw'] ?? null) === $mail->trackingId
        && $request['headers']['Content-Type'] === 'text/html; charset=UTF-8');
});
