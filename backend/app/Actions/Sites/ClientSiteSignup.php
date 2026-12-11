<?php

namespace App\Actions\Sites;

use App\Audit\AuditLogger;
use App\Domain\Counterparties\CounterpartyLinks;
use App\Exceptions\BusinessRuleException;
use App\Mail\ClientSignupMail;
use App\Mail\MailBrand;
use App\Models\Client;
use App\Models\EmailToken;
use App\Models\Organization;
use App\Support\Contact\Phone;
use App\Support\Links;
use App\Support\Security\BlindIndex;
use App\Support\Tenancy\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Cliente se cadastra pela página da barbearia (1.37, K1–K6). O cadastro só entra depois que o
 * e-mail é confirmado; a tela responde igual para quem já é cliente (sem revelar quem é). Já
 * cliente: só marca a origem e o consentimento, sem trocar nome nem telefone.
 *
 * Minimização (LGPD): só nome, e-mail e telefone opcional. CPF nunca é pedido aqui; quando a nota
 * fiscal precisar, a recepção informa na contraparte (cifrado, índice cego, exibido mascarado).
 */
final class ClientSiteSignup
{
    public const VALID_MINUTES = 48 * 60;

    public function __construct(
        private readonly PublicSite $site,
        private readonly AuditLogger $audit,
    ) {}

    public function request(Organization $org, string $name, string $email, ?string $phone): void
    {
        if (! $org->site_client_signup) {
            throw new BusinessRuleException('client_signup_closed', 'Esta barbearia não recebe cadastros pela página.', 403);
        }
        $normalized = null;
        if ($phone !== null && trim($phone) !== '') {
            $normalized = Phone::normalize($phone)
                ?? throw new BusinessRuleException('invalid_phone', 'Telefone inválido. Use DDD + número, ex.: (27) 99999-8888.', 422, ['phone' => ['Telefone inválido.']]);
        }
        $name = trim((string) preg_replace('/\s+/', ' ', $name));
        $email = mb_strtolower(trim($email));
        [, $token] = EmailToken::issue(EmailToken::CLIENT_SIGNUP, self::VALID_MINUTES, organizationId: $org->id,
            payload: ['name' => $name, 'email' => $email, 'phone' => $normalized]);
        Mail::to($email)->send(new ClientSignupMail(explode(' ', $name)[0], $org->publicName(),
            Links::site($org, '/cliente/confirmar/'.$token), MailBrand::forOrganization($org)));
    }

    /** @return array{first_name: string, organization: Organization, existing: bool, client_id: string} */
    public function confirm(string $token): array
    {
        return Tenancy::centralDb()->transaction(function () use ($token) {
            $row = EmailToken::findUsable(EmailToken::CLIENT_SIGNUP, $token)
                ?? throw new BusinessRuleException('invalid_token', 'Link inválido ou vencido. Faça o cadastro de novo pela página da barbearia.', 410);
            /** @var array{name: string, email: string, phone: string|null} $data */
            $data = $row->payload;
            $org = Organization::query()->whereKey($row->organization_id)->first();
            if ($org === null || ! $org->isActive() || ! Tenancy::available($org)) {
                throw new BusinessRuleException('site_not_found', 'Não achamos esta barbearia.', 404);
            }
            $row->consume();

            [$existing, $clientId] = $this->site->inside($org, fn () => DB::transaction(function () use ($data) {
                $index = app(BlindIndex::class);
                // Só o e-mail (comprovado pelo link) identifica o cliente: telefone digitado não dá acesso a cadastro alheio.
                $client = Client::query()->where('email_hash', $index->email($data['email']))->lockForUpdate()->first();
                if ($client !== null) {
                    $client->forceFill(['contact_consent_at' => now(), 'site_signup_at' => $client->site_signup_at ?? now()])->save();
                    $this->audit->record('client.site_confirmed', $client, null, ['origem' => 'pagina']);

                    return [true, $client->id];
                }
                $phoneTaken = $data['phone'] !== null && Client::query()->where('phone_hash', $index->phone($data['phone']))->exists();
                $client = Client::create(['name' => $data['name'], 'email' => $data['email'], 'phone' => $phoneTaken ? null : $data['phone']]);
                $client->forceFill(['site_signup_at' => now(), 'contact_consent_at' => now()])->save();
                CounterpartyLinks::syncClient($client); // contraparte sem documento: CPF só se a recepção informar depois
                $this->audit->record('client.created', $client, null, ['origem' => 'pagina']);

                return [false, $client->id];
            }));

            return ['first_name' => explode(' ', $data['name'])[0], 'organization' => $org, 'existing' => $existing, 'client_id' => $clientId];
        });
    }
}
