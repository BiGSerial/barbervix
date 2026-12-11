<?php

namespace App\Actions\Sites;

use App\Audit\AuditLogger;
use App\Domain\Queue\CheckInLink;
use App\Exceptions\BusinessRuleException;
use App\Mail\ClientLoginMail;
use App\Mail\MailBrand;
use App\Models\Appointment;
use App\Models\Client;
use App\Models\ClientSession;
use App\Models\EmailToken;
use App\Models\Organization;
use App\Models\Service;
use App\Models\Visit;
use App\Support\Contact\Phone;
use App\Support\Links;
use App\Support\Money;
use App\Support\Security\BlindIndex;
use App\Support\Tenancy\Tenancy;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Área do cliente (1.37, M1–M8): entra sem senha, por link enviado ao e-mail do cadastro. Vê os
 * próximos horários (com o link de check-in), o histórico de atendimentos e os dados dele; pode
 * corrigir nome e telefone, sair e pedir a exclusão. Nunca vê CPF, valores pagos, outros clientes
 * ou qualquer dado da barbearia além do público.
 */
final class ClientArea
{
    public const LOGIN_MINUTES = 15;

    public function __construct(
        private readonly PublicSite $site,
        private readonly AuditLogger $audit,
    ) {}

    /** M1: mesma resposta exista ou não o cliente. */
    public function requestLogin(Organization $org, string $email): void
    {
        $email = mb_strtolower(trim($email));
        $client = $this->site->inside($org, fn () => Client::query()->where('email_hash', app(BlindIndex::class)->email($email))
            ->where('status', 'active')->first());
        if ($client === null) {
            return;
        }
        [, $token] = EmailToken::issue(EmailToken::CLIENT_LOGIN, self::LOGIN_MINUTES, organizationId: $org->id, payload: ['client_id' => $client->id]);
        Mail::to($email)->send(new ClientLoginMail(explode(' ', $client->name)[0], $org->publicName(), Links::site($org, '/cliente/entrar/'.$token), MailBrand::forOrganization($org)));
    }

    /**
     * M2: troca o link do e-mail por uma sessão (cookie). Devolve o código da sessão.
     *
     * @return array{token: string, organization: Organization}
     */
    public function openFromLogin(string $token): array
    {
        return Tenancy::centralDb()->transaction(function () use ($token) {
            $row = EmailToken::findUsable(EmailToken::CLIENT_LOGIN, $token)
                ?? throw new BusinessRuleException('invalid_token', 'Link inválido ou vencido. Peça um novo na página da barbearia.', 410);
            /** @var array{client_id: string} $data */
            $data = $row->payload;
            $org = Organization::query()->whereKey($row->organization_id)->firstOrFail();
            $row->consume();

            return ['token' => $this->open($org, $data['client_id']), 'organization' => $org];
        });
    }

    public function open(Organization $org, string $clientId): string
    {
        $token = Str::random(48);
        ClientSession::create([
            'organization_id' => $org->id, 'client_id' => $clientId, 'token_hash' => EmailToken::hash($token),
            'expires_at' => now()->addDays(ClientSession::DAYS),
        ]);
        $this->site->inside($org, fn () => $this->audit->record('client.area_login', Client::query()->find($clientId)));

        return $token;
    }

    /** M3: sessão válida, com a barbearia ainda no ar e o cliente ativo; senão, null (a tela pede o e-mail de novo). */
    public function resolve(?string $token): ?ClientSession
    {
        if ($token === null || strlen($token) !== 48) {
            return null;
        }
        $session = ClientSession::query()->where('token_hash', EmailToken::hash($token))->whereNull('revoked_at')->where('expires_at', '>', now())->first();
        if ($session === null) {
            return null;
        }
        if ($session->last_used_at === null || $session->last_used_at->lt(now()->subMinutes(10))) {
            $session->forceFill(['last_used_at' => now()])->save();
        }

        return $session;
    }

    public function organizationOf(ClientSession $session): ?Organization
    {
        $org = Organization::query()->whereKey($session->organization_id)->first();

        return $org !== null && $org->isActive() && Tenancy::available($org) ? $org : null;
    }

    /** @return array<string, mixed> */
    public function me(Organization $org, ClientSession $session): array
    {
        $site = $this->site->show($org);

        return $this->site->inside($org, function () use ($session, $site) {
            $client = $this->client($session);
            $upcoming = Appointment::query()->with(['unit', 'professional', 'items'])
                ->where('client_id', $client->id)->where('status', Appointment::SCHEDULED)->where('ends_at', '>=', now())
                ->orderBy('starts_at')->limit(10)->get();
            $history = Visit::query()->with(['unit', 'professional'])->where('client_id', $client->id)->where('status', Visit::DONE)
                ->orderByDesc('finished_at')->limit(20)->get();
            $serviceNames = Service::query()->whereIn('id', $history->pluck('service_ids')->flatten()->filter()->unique()->values()->all())->pluck('name', 'id');

            return [
                'site' => collect($site)->only(['subdomain', 'name', 'palette', 'theme', 'logo_url', 'units'])->all(),
                'client' => [
                    'name' => $client->name,
                    'first_name' => explode(' ', $client->name)[0],
                    'email' => $client->email,
                    'phone' => $client->phone === null ? null : Phone::format($client->phone),
                    'since' => $client->created_at?->setTimezone('America/Sao_Paulo')->translatedFormat('F \d\e Y'),
                    'contact_consent' => $client->contact_consent_at !== null,
                    'deletion_requested' => $client->deletion_requested_at !== null,
                ],
                'upcoming' => $upcoming->map(fn (Appointment $a) => [
                    'id' => $a->id,
                    'date_label' => ucfirst($a->starts_at->copy()->setTimezone($a->unit->timezone)->translatedFormat('l, d \d\e F')),
                    'time' => $a->starts_at->copy()->setTimezone($a->unit->timezone)->format('H:i'),
                    'unit' => $a->unit->name,
                    'professional' => $a->professional->display_name,
                    'services' => $a->items->sortBy('position')->pluck('name')->values()->all(),
                    'estimated_total_label' => Money::format($a->estimated_total_cents),
                    'check_in_path' => '/c/'.CheckInLink::token($a),
                ])->values()->all(),
                'history' => $history->map(fn (Visit $v) => [
                    'date_label' => ($v->finished_at ?? $v->checked_in_at)->copy()->setTimezone($v->unit->timezone)->format('d/m/Y'),
                    'unit' => $v->unit->name,
                    'professional' => $v->professional?->display_name,
                    'services' => array_values(array_filter(array_map(fn ($id) => $serviceNames[$id] ?? null, $v->service_ids ?? []))),
                ])->values()->all(),
            ];
        });
    }

    /** M5: nome e telefone; e-mail não muda por aqui (é a chave de entrada). */
    public function update(Organization $org, ClientSession $session, string $name, ?string $phone): void
    {
        $this->site->inside($org, function () use ($session, $name, $phone) {
            $client = $this->client($session);
            $normalized = null;
            if ($phone !== null && trim($phone) !== '') {
                $normalized = Phone::normalize($phone)
                    ?? throw new BusinessRuleException('invalid_phone', 'Telefone inválido. Use DDD + número, ex.: (27) 99999-8888.', 422, ['phone' => ['Telefone inválido.']]);
                $taken = Client::query()->where('phone_hash', app(BlindIndex::class)->phone($normalized))->whereKeyNot($client->id)->exists();
                if ($taken) {
                    throw new BusinessRuleException('phone_taken', 'Este telefone já está em outro cadastro. Fale com a barbearia.', 422, ['phone' => ['Telefone já cadastrado.']]);
                }
            }
            $client->fill(['name' => trim((string) preg_replace('/\s+/', ' ', $name)), 'phone' => $normalized])->save();
            $this->audit->record('client.area_updated', $client, null, ['campos' => ['nome', 'telefone']]);
        });
    }

    /** M7: registra o pedido para a barbearia tratar (pode haver guarda obrigatória de dados fiscais) e encerra o acesso. */
    public function requestDeletion(Organization $org, ClientSession $session): void
    {
        $this->site->inside($org, function () use ($session) {
            $client = $this->client($session);
            $client->forceFill(['deletion_requested_at' => $client->deletion_requested_at ?? now(), 'contact_consent_at' => null])->save();
            $this->audit->record('client.deletion_requested', $client);
        });
        ClientSession::query()->where('organization_id', $session->organization_id)->where('client_id', $session->client_id)
            ->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }

    public function close(ClientSession $session): void
    {
        $session->forceFill(['revoked_at' => now()])->save();
    }

    private function client(ClientSession $session): Client
    {
        $client = Client::query()->whereKey($session->client_id)->where('status', 'active')->first();
        if ($client === null) {
            throw new BusinessRuleException('client_unavailable', 'Seu cadastro não está disponível. Fale com a barbearia.', 401);
        }

        return $client;
    }
}
