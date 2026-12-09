<?php

namespace App\Domain\Audit;

use App\Support\Money;

/**
 * Textos legíveis do histórico (auditoria). Ficam no servidor para que web,
 * Android e relatórios mostrem a mesma descrição.
 */
final class AuditCatalog
{
    /** Categorias para filtro rápido: chave => [rótulo, prefixos de ação]. */
    public const CATEGORIES = [
        'access' => ['Acessos', ['auth.', 'user.']],
        'team' => ['Equipe', ['member.']],
        'units' => ['Unidades', ['unit.', 'station.']],
        'catalog' => ['Serviços e profissionais', ['service.', 'professional.']],
        'blocks' => ['Folgas e bloqueios', ['time_block.', 'extra_hours.', 'time_off.']],
        'agenda' => ['Agenda', ['appointment.']],
        'queue' => ['Presença e fila', ['visit.', 'queue.']],
        'displays' => ['Painel da TV', ['display.']],
        'tabs' => ['Comandas', ['tab.']],
        'cash' => ['Caixa', ['cash.', 'payment_method.']],
        'products' => ['Produtos e estoque', ['product.', 'stock.', 'consumption.']],
        'commission' => ['Comissão', ['commission_rule.', 'commission_payout.', 'adjustment.']],
        'offline' => ['Contingência offline', ['offline.']],
        'clients' => ['Clientes', ['client.']],
        'organization' => ['Barbearia', ['organization.']],
    ];

    private const ACTIONS = [
        'auth.login' => 'Entrou no sistema',
        'auth.login_failed' => 'Tentativa de acesso recusada',
        'auth.password_changed' => 'Trocou a senha',
        'auth.logout' => 'Saiu do sistema',
        'auth.password_reset_by_support' => 'Senha redefinida pelo suporte',
        'user.registered_by_invite' => 'Conta criada pelo convite',
        'organization.created' => 'Barbearia criada',
        'demo.restored' => 'Demonstração restaurada',
        'organization.branding_updated' => 'Marca atualizada',
        'organization.logo_updated' => 'Logo atualizado',
        'organization.logo_removed' => 'Logo removido',
        'unit.created' => 'Unidade criada',
        'unit.updated' => 'Unidade alterada',
        'member.created' => 'Pessoa adicionada à equipe',
        'member.updated' => 'Acesso alterado',
        'member.disabled' => 'Acesso desativado',
        'member.active' => 'Acesso reativado',
        'member.invited' => 'Convite de equipe enviado',
        'member.invite_resent' => 'Convite de equipe reenviado',
        'member.invite_revoked' => 'Convite de equipe cancelado',
        'member.invite_declined' => 'Convite de equipe recusado',
        'member.invite_accepted' => 'Convite de equipe aceito',
        'unit.hours_updated' => 'Horário de funcionamento alterado',
        'station.created' => 'Cadeira criada',
        'station.updated' => 'Cadeira alterada',
        'service.created' => 'Serviço criado',
        'service.updated' => 'Serviço alterado',
        'service.supplies_updated' => 'Ficha técnica do serviço alterada',
        'professional.created' => 'Profissional cadastrado',
        'professional.updated' => 'Profissional alterado',
        'professional.schedule_updated' => 'Expediente alterado',
        'professional.day_station_set' => 'Cadeira do dia definida',
        'time_block.created' => 'Folga ou bloqueio lançado',
        'extra_hours.created' => 'Horário extra aberto',
        'extra_hours.deleted' => 'Horário extra removido',
        'time_off.requested' => 'Folga ou férias pedida',
        'time_off.approved' => 'Folga ou férias aprovada',
        'time_off.rejected' => 'Folga ou férias recusada',
        'time_off.cancelled' => 'Pedido de folga cancelado',
        'time_block.deleted' => 'Folga ou bloqueio removido',
        'appointment.created' => 'Agendamento criado',
        'appointment.rescheduled' => 'Agendamento remarcado',
        'appointment.cancelled' => 'Agendamento cancelado',
        'appointment.no_show' => 'Marcado como não compareceu',
        'visit.checked_in' => 'Check-in feito',
        'visit.walk_in' => 'Encaixe na fila',
        'tab.paid' => 'Comanda paga (forma informada pelo caixa)',
        'tab.refunded' => 'Pagamento estornado',
        'cash.opened' => 'Caixa aberto',
        'cash.supply' => 'Reforço no caixa',
        'cash.withdrawal' => 'Sangria do caixa',
        'cash.closed' => 'Caixa fechado',
        'payment_method.created' => 'Forma de pagamento criada',
        'payment_method.updated' => 'Forma de pagamento alterada',
        'commission_rule.created' => 'Regra de comissão criada',
        'commission_rule.ended' => 'Regra de comissão encerrada',
        'commission_rule.deleted' => 'Regra de comissão excluída',
        'commission_payout.created' => 'Acerto de comissão emitido (recibo)',
        'commission_payout.signed' => 'Recibo assinado pelo profissional',
        'commission_payout.disputed' => 'Recibo contestado pelo profissional',
        'commission_payout.cancelled' => 'Recibo cancelado',
        'product.created' => 'Produto cadastrado',
        'product.updated' => 'Produto alterado',
        'product.cost_updated' => 'Custo atualizado pela reposição',
        'product.price_recalculated' => 'Preço recalculado pela margem',
        'product.prices_adjusted' => 'Preços reajustados em lote',
        'pricing.updated' => 'Regras de preço alteradas',
        'product_category.created' => 'Categoria de produto criada',
        'product_category.updated' => 'Categoria de produto alterada',
        'stock.entry' => 'Entrada no estoque',
        'stock.count' => 'Contagem de estoque',
        'stock.loss' => 'Perda ou uso interno',
        'stock.min_updated' => 'Estoque mínimo alterado',
        'consumption.created' => 'Consumo lançado na conta do profissional',
        'consumption.cancelled' => 'Consumo do profissional cancelado',
        'bill.created' => 'Conta a pagar lançada',
        'bill.updated' => 'Conta a pagar alterada',
        'bill.paid' => 'Conta a pagar paga',
        'bill.unpaid' => 'Baixa de conta a pagar desfeita',
        'bill.cancelled' => 'Conta a pagar cancelada',
        'recurring.created' => 'Gasto fixo cadastrado',
        'recurring.updated' => 'Gasto fixo alterado',
        'adjustment.created' => 'Vale ou bônus registrado na conta do profissional',
        'adjustment.cancelled' => 'Vale ou bônus cancelado',
        'offline.device_registered' => 'Aparelho de contingência cadastrado',
        'offline.device_revoked' => 'Aparelho de contingência revogado',
        'offline.device_blocked' => 'Aparelho bloqueado: diário inconsistente',
        'offline.grant_issued' => 'Autorização offline emitida',
        'offline.pin_set' => 'PIN offline definido',
        'offline.synced' => 'Registros offline sincronizados',
        'offline.review_resolved' => 'Revisão offline resolvida',
        'tab.opened' => 'Comanda aberta',
        'tab.item_added' => 'Serviço lançado na comanda',
        'tab.item_removed' => 'Serviço removido da comanda',
        'tab.item_updated' => 'Profissional do serviço alterado',
        'tab.item_discounted' => 'Desconto no serviço',
        'tab.item_courtesy' => 'Cortesia no serviço',
        'tab.adjusted' => 'Desconto geral ou acréscimo na comanda',
        'tab.closed' => 'Comanda fechada para pagamento',
        'tab.reopened' => 'Comanda reaberta',
        'tab.cancelled' => 'Comanda cancelada',
        'display.created' => 'Tela do painel criada',
        'display.updated' => 'Tela do painel alterada',
        'display.pairing_started' => 'Código para conectar TV gerado',
        'display.paired' => 'TV conectada ao painel',
        'display.disconnected' => 'TV desconectada do painel',
        'visit.called' => 'Cliente chamado',
        'queue.closed' => 'Fila encerrada',
        'queue.reopened' => 'Fila reaberta',
        'visit.recalled' => 'Cliente chamado de novo',
        'visit.missed' => 'Não apareceu na 2ª chamada: saiu da fila',
        'visit.missed_requeued' => 'Não apareceu: voltou para a fila',
        'visit.requeued' => 'Voltou para a fila',
        'visit.reassigned' => 'Cliente remanejado',
        'visit.left' => 'Desistiu',
        'visit.started' => 'Atendimento iniciado',
        'visit.finished' => 'Atendimento finalizado',
        'client.created' => 'Cliente cadastrado',
        'client.updated' => 'Cliente alterado',
    ];

    private const FIELDS = [
        'name' => 'Nome',
        'display_name' => 'Nome de exibição',
        'brand_color' => 'Cor da marca',
        'logo' => 'Logo',
        'timezone' => 'Fuso horário',
        'phone' => 'Telefone',
        'address_line' => 'Endereço',
        'city' => 'Cidade',
        'state' => 'UF',
        'latitude' => 'Latitude',
        'longitude' => 'Longitude',
        'checkin_radius_m' => 'Raio de check-in (m)',
        'status' => 'Situação',
        'role' => 'Perfil',
        'role_id' => 'Perfil',
        'all_units' => 'Todas as unidades',
        'unit_ids' => 'Unidades',
        'scope' => 'Fila de',
        'source' => 'Origem',
        'period' => 'Período',
        'units' => 'Unidades',
        'user_id' => 'Pessoa',
        'reason' => 'Motivo',
        'description' => 'Descrição',
        'duration_min' => 'Duração (min)',
        'buffer_min' => 'Intervalo após (min)',
        'price_cents' => 'Preço',
        'services' => 'Serviços',
        'schedule' => 'Expediente',
        'hours' => 'Horário',
        'unit' => 'Unidade',
        'unit_id' => 'Unidade',
        'professional_id' => 'Profissional',
        'station_id' => 'Cadeira',
        'membership_id' => 'Acesso vinculado',
        'sector' => 'Setor',
        'kind' => 'Tipo',
        'starts_at' => 'Início',
        'ends_at' => 'Fim',
        'client' => 'Cliente',
        'method' => 'Forma',
        'late' => 'Atrasado',
        'calls' => 'Chamadas',
        'late_tolerance_min' => 'Tolerância de atraso (min)',
        'checkin_deadline_min' => 'Prazo do check-in do agendado (min)',
        'appointment_priority' => 'Prioridade do agendado',
        'priority' => 'Prioridade',
        'professional' => 'Profissional',
        'slot_interval_min' => 'Intervalo da agenda (min)',
        'panel_name_format' => 'Nome no painel',
        'number' => 'Número',
        'total' => 'Total',
        'item' => 'Serviço',
        'quantity' => 'Quantidade',
        'price' => 'Preço',
        'discount' => 'Desconto',
        'surcharge' => 'Acréscimo',
        'courtesy' => 'Cortesia',
        'automatic' => 'Automático',
        'show_professional' => 'Mostrar profissional',
        'layout' => 'Modelo da tela',
        'sound' => 'Som',
        'highlight_sec' => 'Destaque (s)',
        'history_count' => 'Chamadas anteriores',
        'sectors' => 'Setores',
        'validade' => 'Validade',
        'opening' => 'Fundo de troco',
        'amount' => 'Valor',
        'methods' => 'Formas',
        'change' => 'Troco',
        'active' => 'Ativa',
        'applied' => 'Aplicados',
        'rejected' => 'Recusados',
        'flagged' => 'Com alerta',
        'operators' => 'Operadores',
        'expires' => 'Validade',
        'note' => 'Nota',
        'code' => 'Código',
        'sequence' => 'Sequência',
        'valid_from' => 'Início',
        'valid_until' => 'Fim',
        'barcode' => 'Código',
        'cost' => 'Custo',
        'staff_price' => 'Preço para a equipe',
        'pricing' => 'Preço de venda',
        'markup' => 'Margem',
        'package' => 'Embalagem',
        'variation' => 'Variação',
        'category' => 'Categoria',
        'staff_withdrawal' => 'Quando o profissional retira',
        'charged' => 'Cobrança',
        'rule' => 'Regra',
        'prices' => 'Preços',
        'default_markup_percent' => 'Margem padrão (%)',
        'rounding' => 'Arredondamento',
        'staff_rule' => 'Preço para a equipe',
        'staff_markup_percent' => 'Margem mínima da equipe (%)',
        'product' => 'Produto',
        'date' => 'Data',
        'consumption' => 'Consumo',
        'supplies' => 'Ficha técnica',
        'usage' => 'Uso',
        'balance' => 'Saldo',
        'minimum' => 'Estoque mínimo',
        'net' => 'Valor líquido',
    ];

    private const VALUES = [
        'active' => 'Ativo',
        'inactive' => 'Inativo',
        'disabled' => 'Desativado',
        'professionals' => 'Profissionais',
        'calls' => 'Chamadas',
    ];

    public static function title(string $action): string
    {
        return self::ACTIONS[$action] ?? $action;
    }

    /**
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     * @return list<array{field: string, label: string, from: string|null, to: string|null}>
     */
    public static function changes(?array $old, ?array $new): array
    {
        $fields = array_unique(array_merge(array_keys($old ?? []), array_keys($new ?? [])));
        $changes = [];
        foreach ($fields as $field) {
            if (in_array($field, ['id', 'organization_id', 'created_at', 'updated_at'], true)) {
                continue;
            }
            $changes[] = [
                'field' => $field,
                'label' => self::FIELDS[$field] ?? $field,
                'from' => $old === null ? null : self::format($old[$field] ?? null, $field),
                'to' => $new === null ? null : self::format($new[$field] ?? null, $field),
            ];
        }

        return $changes;
    }

    /** @return list<string>|null */
    public static function prefixesFor(string $category): ?array
    {
        return self::CATEGORIES[$category][1] ?? null;
    }

    private static function format(mixed $value, string $field = ''): ?string
    {
        if ($field === 'price_cents' && is_int($value)) {
            return Money::format($value);
        }
        if (is_array($value) && ! array_is_list($value)) {
            // Mapa (ex.: preço por unidade): "Centro: padrão, Praia: R$ 55,00".
            return implode(', ', array_map(
                fn ($k, $v) => $k.': '.($v === null ? 'padrão' : (is_int($v) && $field === 'units' ? Money::format($v) : (is_scalar($v) ? (string) $v : json_encode($v)))),
                array_keys($value), $value,
            ));
        }

        return match (true) {
            $value === null => null,
            is_bool($value) => $value ? 'Sim' : 'Não',
            is_array($value) => implode(', ', array_map(fn ($v) => is_scalar($v) ? (string) $v : (string) json_encode($v), $value)),
            is_string($value) => self::VALUES[$value] ?? $value,
            is_scalar($value) => (string) $value,
            default => (string) json_encode($value),
        };
    }
}
