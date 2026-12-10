<?php

namespace App\Actions\Finance;

use App\Audit\AuditLogger;
use App\Exceptions\BusinessRuleException;
use App\Models\ChartAccount;
use App\Models\CostCenter;
use App\Models\FinancialAccount;
use App\Models\PaymentMethod;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Cadastros do registro financeiro (1.24b): subcontas do plano gerencial, centros de custo, contas
 * financeiras (representam contas externas da barbearia; nenhum dinheiro passa pelo BarberVix) e a
 * conta onde cai cada forma de pagamento.
 */
final class ManageFinanceSetup
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** Subconta: herda natureza e grupo do DRE da conta do sistema; código sequencial "pai.n". */
    public function createChartAccount(ChartAccount $parent, string $name): ChartAccount
    {
        if ($parent->parent_id !== null) {
            throw new BusinessRuleException('invalid_chart_parent', 'Subcontas ficam só um nível abaixo das contas do sistema.', 422, ['parent_id' => ['Conta inválida.']]);
        }

        return DB::transaction(function () use ($parent, $name) {
            ChartAccount::query()->whereKey($parent->id)->lockForUpdate()->first();
            $n = ChartAccount::query()->where('parent_id', $parent->id)->count() + 1;
            $account = ChartAccount::create([
                'parent_id' => $parent->id, 'code' => $parent->code.'.'.$n, 'name' => self::clean($name),
                'nature' => $parent->nature, 'dre_group' => $parent->dre_group, 'system' => false, 'active' => true,
            ]);
            $this->audit->record('chart_account.created', $account, null, ['code' => $account->code, 'name' => $account->name]);

            return $account;
        });
    }

    /** @param  array{name?: string, active?: bool}  $data */
    public function updateChartAccount(ChartAccount $account, array $data): ChartAccount
    {
        if ($account->system && array_key_exists('active', $data) && ! $data['active']) {
            throw new BusinessRuleException('system_chart_account', 'Contas do sistema não podem ser desativadas (o DRE depende delas).', 409);
        }

        return DB::transaction(function () use ($account, $data) {
            $before = ['name' => $account->name, 'active' => $account->active];
            $account->fill(array_filter(['name' => isset($data['name']) ? self::clean($data['name']) : null, 'active' => $data['active'] ?? null], fn ($v) => $v !== null))->save();
            $this->audit->record('chart_account.updated', $account, $before, ['name' => $account->name, 'active' => $account->active]);

            return $account;
        });
    }

    /** @param  array{code?: string, name?: string, unit_id?: string|null, active?: bool}  $data */
    public function saveCostCenter(?CostCenter $center, array $data): CostCenter
    {
        try {
            return DB::transaction(function () use ($center, $data) {
                $center ??= new CostCenter;
                $before = $center->exists ? $center->only(['code', 'name', 'active']) : null;
                $center->fill(array_intersect_key($data, array_flip(['code', 'name', 'unit_id', 'active'])));
                if (isset($data['name'])) {
                    $center->name = self::clean($data['name']);
                }
                $center->save();
                $this->audit->record($before === null ? 'cost_center.created' : 'cost_center.updated', $center, $before, $center->only(['code', 'name', 'active']), $center->unit_id);

                return $center;
            });
        } catch (UniqueConstraintViolationException) {
            throw new BusinessRuleException('duplicate_code', 'Já existe um centro de custo com esse código.', 409, ['code' => ['Código repetido.']]);
        }
    }

    /** @param  array<string, mixed>  $data */
    public function saveFinancialAccount(?FinancialAccount $account, array $data, ?string $actorId): FinancialAccount
    {
        if ($account?->kind === 'cash_drawer' && isset($data['kind']) && $data['kind'] !== 'cash_drawer') {
            throw new BusinessRuleException('cash_drawer_fixed', 'A gaveta do caixa é criada pelo sistema e não muda de tipo.', 409);
        }
        if (($account === null || $account->kind !== 'cash_drawer') && ($data['kind'] ?? null) === 'cash_drawer') {
            throw new BusinessRuleException('cash_drawer_fixed', 'A gaveta de cada unidade já existe; cadastre aqui contas bancárias, maquininhas e provedores.', 422, ['kind' => ['Tipo reservado.']]);
        }
        if (isset($data['account_hint']) && ! preg_match('/^[0-9Xx\-]{0,6}$/', (string) $data['account_hint'])) {
            throw new BusinessRuleException('invalid_account_hint', 'Guarde só os últimos dígitos da conta (até 6), nunca o número completo.', 422, ['account_hint' => ['Até 6 dígitos.']]);
        }

        return DB::transaction(function () use ($account, $data, $actorId) {
            $account ??= new FinancialAccount(['created_by' => $actorId]);
            $before = $account->exists ? $account->only(['kind', 'name', 'institution', 'active', 'opening_balance_cents']) : null;
            $account->fill(array_intersect_key($data, array_flip(['unit_id', 'fiscal_entity_id', 'kind', 'name', 'institution', 'account_hint', 'opening_balance_cents', 'opening_on', 'active'])));
            $account->save();
            $this->audit->record($before === null ? 'financial_account.created' : 'financial_account.updated', $account, $before,
                $account->only(['kind', 'name', 'institution', 'active', 'opening_balance_cents']), $account->unit_id);

            return $account;
        });
    }

    public function mapPaymentMethod(PaymentMethod $method, ?FinancialAccount $account): PaymentMethod
    {
        if ($method->kind === 'cash') {
            throw new BusinessRuleException('cash_goes_to_drawer', 'Dinheiro sempre cai na gaveta do caixa da unidade.', 422);
        }
        if ($account !== null && $account->kind === 'cash_drawer') {
            throw new BusinessRuleException('invalid_financial_account', 'Escolha uma conta bancária, maquininha ou provedor.', 422);
        }

        return DB::transaction(function () use ($method, $account) {
            $before = $method->financial_account_id;
            $method->forceFill(['financial_account_id' => $account?->id])->save();
            $this->audit->record('payment_method.account_mapped', $method, ['financial_account_id' => $before], ['financial_account' => $account?->name], $method->unit_id);

            return $method;
        });
    }

    private static function clean(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }
}
