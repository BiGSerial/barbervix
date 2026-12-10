<?php

namespace App\Actions\Checkout;

use App\Audit\AuditLogger;
use App\Domain\Checkout\CheckoutProviders;
use App\Exceptions\BusinessRuleException;
use App\Models\CheckoutLink;
use App\Models\Tab;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Link do autoatendimento (1.33d): a equipe gera para a comanda fechada; o cliente abre no celular
 * e escolhe pagar por QR, Pix ou maquininha. Só o hash do token fica no banco; um link ativo por
 * comanda; preso à versão da comanda (mudou a comanda, o link morre).
 */
final class ManageCheckoutLink
{
    public function __construct(private readonly AuditLogger $audit, private readonly CheckoutProviders $providers) {}

    /** @return array{link: CheckoutLink, token: string} */
    public function create(Tab $tab, int $version): array
    {
        if ($this->providers->current() === null) {
            throw new BusinessRuleException('checkout_unavailable', 'Cobrança externa indisponível: nenhuma operadora conectada.', 503);
        }
        $token = Str::random(43);

        return DB::transaction(function () use ($tab, $version, $token) {
            $locked = Tab::query()->whereKey($tab->id)->lockForUpdate()->firstOrFail();
            if ($locked->version !== $version) {
                throw new BusinessRuleException('tab_changed', 'A comanda mudou. Confira os dados atualizados.', 409);
            }
            if ($locked->status !== Tab::CLOSED) {
                throw new BusinessRuleException('tab_not_payable', 'A comanda precisa estar aguardando pagamento.', 409);
            }
            CheckoutLink::query()->where('tab_id', $locked->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $link = CheckoutLink::query()->create(['unit_id' => $locked->unit_id, 'tab_id' => $locked->id, 'tab_version' => $locked->version,
                'token_hash' => hash('sha256', $token), 'expires_at' => now()->addMinutes((int) config('checkout.link_minutes')), 'created_by' => auth()->id()]);
            $this->audit->record('checkout.link_created', $link, null, ['tab' => $locked->number], $locked->unit_id);

            return ['link' => $link, 'token' => $token];
        });
    }

    public function revoke(CheckoutLink $link): void
    {
        $link->forceFill(['revoked_at' => now()])->save();
        $this->audit->record('checkout.link_revoked', $link, null, null, $link->unit_id);
    }
}
