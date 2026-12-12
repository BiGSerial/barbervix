<?php

namespace App\Providers;

use App\Domain\Fiscal\Providers\FiscalProvider;
use App\Domain\Fiscal\Providers\NationalNfseProvider;
use App\Domain\Ledger\ChartOfAccounts;
use App\Domain\Monitoring\MailTracker;
use App\Domain\Offline\OfflineReplay;
use App\Domain\Usage\UsageMeter;
use App\Mail\MailBrand;
use App\Mail\Transport\KingHostTransport;
use App\Support\Database\UtcPostgresConnection;
use App\Support\Security\BlindIndex;
use App\Support\Tenancy\EncryptedTenantCredentials;
use App\Support\Tenancy\TenancyIndex;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantCredentials;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Toda data enviada ao PostgreSQL vai em UTC (ver UtcPostgresConnection).
        Connection::resolverFor('pgsql', fn ($pdo, $database, $prefix, $config) => new UtcPostgresConnection($pdo, $database, $prefix, $config));
        // Um contexto por requisição/job (scoped), nunca compartilhado entre requisições.
        $this->app->scoped(TenantContext::class);
        // Cobrança externa (1.33a): só o simulador existe; operadora real depende de homologação.
        $this->app->bind(FiscalProvider::class, NationalNfseProvider::class);
        // Senhas dos bancos das barbearias (ADR-0009): hoje cifradas no central; amanhã um cofre.
        $this->app->singleton(TenantCredentials::class, EncryptedTenantCredentials::class);
        $this->app->scoped(OfflineReplay::class);
        $this->app->singleton(BlindIndex::class, fn () => new BlindIndex(config('app.blind_index_key')));
    }

    public function boot(): void
    {
        // Índice central de vínculos e convites, espelho de perfil (ADR-0008).
        TenancyIndex::register();
        // Worker de fila é longo: o cache de ids do plano de contas não atravessa jobs (1.24b).
        Event::listen(JobProcessing::class, fn () => ChartOfAccounts::forget());
        // E-mail pela API da KingHost (MAIL_MAILER=kinghost).
        Mail::extend('kinghost', fn () => new KingHostTransport((array) config('services.kinghost_smtp')));
        // 1.38 (U3): e-mails com a marca da barbearia contam no consumo dela (por destinatário, como o provedor).
        // 1.40 (M2): linha do tempo de cada e-mail (tempo da chamada ao provedor e id dele).
        Event::listen(MessageSending::class, function (MessageSending $event) {
            if (is_string($id = $event->data['trackingId'] ?? null)) {
                MailTracker::attempt($id);
            }
        });
        Event::listen(MessageSent::class, function (MessageSent $event) {
            if (is_string($id = $event->data['trackingId'] ?? null)) {
                MailTracker::sent($id, $event->sent->getMessageId());
            }
            $brand = $event->data['brand'] ?? null;
            if ($brand instanceof MailBrand && $brand->organizationId !== null) {
                UsageMeter::hit($brand->organizationId, 'emails_sent', max(1, count($event->sent->getEnvelope()->getRecipients())));
            }
        });

        // Atributo inexistente, lazy loading e mass assignment silencioso viram erro em dev/teste.
        Model::shouldBeStrict(! $this->app->isProduction());

        RateLimiter::for('login', function (Request $request) {
            $email = mb_strtolower((string) $request->input('email'));

            return [
                Limit::perMinute(5)->by('login:'.hash('sha256', $email).'|'.$request->ip()),
                Limit::perMinute(30)->by('login-ip:'.$request->ip()),
            ];
        });

        // Painel Vixforge (S3): por conta de administrador.
        RateLimiter::for('platform', fn (Request $request) => Limit::perMinute(60)->by('platform:'.$request->user()?->getAuthIdentifier()));

        RateLimiter::for('sensitive', fn (Request $request) => Limit::perMinute(5)->by(
            'sensitive:'.($request->user()?->getAuthIdentifier() ?? $request->ip()),
        ));

        // Comprovantes (1.27): envio e download de arquivos, por pessoa.
        RateLimiter::for('documents', fn (Request $request) => Limit::perMinute(30)->by('documents:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Link de check-in: 10 tentativas por minuto por link e por IP (P5).
        RateLimiter::for('checkin', fn (Request $request) => [
            Limit::perMinute(10)->by('checkin:'.sha1((string) $request->route('token'))),
            Limit::perMinute(30)->by('checkin-ip:'.$request->ip()),
        ]);

        // TV: 5 tentativas de código por minuto por IP (T3); estado do painel com folga para a consulta de 5 s.
        // Link do convite de equipe (1.1c): 10 por minuto por código e 30 por IP.
        RateLimiter::for('invite', fn (Request $request) => [
            Limit::perMinute(10)->by('invite:'.sha1((string) $request->route('token'))),
            Limit::perMinute(30)->by('invite-ip:'.$request->ip()),
        ]);

        // 1.37: cadastros, nova senha e link de entrada do cliente: cada envio manda e-mail.
        RateLimiter::for('signup', fn (Request $request) => [
            Limit::perMinute(5)->by('signup-ip:'.$request->ip()),
            Limit::perHour(5)->by('signup-mail:'.sha1(mb_strtolower(trim($request->string('email')->toString())))),
        ]);
        RateLimiter::for('site', fn (Request $request) => Limit::perMinute(60)->by('site:'.$request->ip()));
        RateLimiter::for('client-area', fn (Request $request) => Limit::perMinute(60)->by('client:'.sha1(is_string($request->cookie('bvx_cliente')) ? $request->cookie('bvx_cliente') : '').'|'.$request->ip()));

        RateLimiter::for('webhook', fn (Request $request) => Limit::perMinute(600)->by('webhook:'.$request->ip()));
        RateLimiter::for('tv-pair', fn (Request $request) => Limit::perMinute(5)->by('tv-pair:'.$request->ip()));
        RateLimiter::for('tv', fn (Request $request) => Limit::perMinute(60)->by('tv:'.sha1((string) $request->bearerToken()).'|'.$request->ip()));
        // Imagens do painel (1.35): a TV guarda em memória; o limite só segura abuso do token.
        RateLimiter::for('tv-media', fn (Request $request) => Limit::perMinute(240)->by('tvm:'.sha1((string) $request->bearerToken()).'|'.$request->ip()));

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(240)->by(
            $request->user()?->getAuthIdentifier() ?? $request->ip(),
        ));
    }
}
