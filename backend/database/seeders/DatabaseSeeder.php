<?php

namespace Database\Seeders;

use App\Actions\Organizations\CreateOrganization;
use App\Actions\Units\SaveUnit;
use App\Domain\Access\SystemRole;
use App\Domain\Products\Barcode;
use App\Domain\Products\StockLedger;
use App\Models\Client;
use App\Models\CommissionRule;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Professional;
use App\Models\Role;
use App\Models\Service;
use App\Models\ServiceSupply;
use App\Models\Station;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\UnitHour;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Support\Contact\Phone;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Dados de DEMONSTRAÇÃO para desenvolvimento local. Nunca rodar em produção.
 * Logins (senha demo12345): dono@, recepcao@ e joao@demo.barbervix.local; vixforge@ (painel Vixforge, S3)
 */
class DatabaseSeeder extends Seeder
{
    public function run(CreateOrganization $create, SaveUnit $saveUnit, TenantContext $context): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Seeder de demonstração não roda em produção.');
        }

        if (Organization::query()->where('slug', 'barbearia-demo')->exists()) {
            $this->command->info('Organização de demonstração já existe; nada a fazer.');

            return;
        }

        $result = $create('Barbearia Demo', 'Dono Demo', 'dono@demo.barbervix.local');

        /** @var User $owner */
        $owner = $result['owner'];
        $owner->forceFill(['password' => 'demo12345', 'must_change_password' => false])->save();

        $context->set($result['organization'], null);
        $unit = $saveUnit(null, [
            'name' => 'Centro',
            'timezone' => 'America/Sao_Paulo',
            'city' => 'Vitória',
            'state' => 'ES',
            'latitude' => -20.3194,
            'longitude' => -40.3378,
            'checkin_radius_m' => 150,
        ]);
        $this->catalog($unit);
        foreach ([['Cadeira 1', 'Salão'], ['Cadeira 2', 'Salão'], ['Cadeira 3', 'Mezanino']] as [$name, $sector]) {
            Station::create(['unit_id' => $unit->id, 'name' => $name, 'sector' => $sector]);
        }
        // Regra geral de comissão para a demonstração (1.8).
        CommissionRule::create(['type' => 'percent', 'percent_bp' => 4000, 'valid_from' => now('America/Sao_Paulo')->startOfMonth()->toDateString()]);
        // Produtos de exemplo com estoque (1.10). Códigos fictícios com dígito verificador válido.
        $category = ProductCategory::query()->pluck('id', 'name'); // Bar, Loja e Insumo (1.20b)
        foreach ([['Pomada matte 120 g', '7891000000014', 3990, 1800, 12, 4, null], ['Óleo para barba 30 ml', '7891000000021', 4590, 2100, 3, 5, null], ['Shampoo 2 em 1', '7891000000038', 2990, 1200, 0, 3, null],
            // Bar (1.15): o refrigerante tem preço para a equipe.
            ['Refrigerante lata 350 ml', '7891000000045', 600, 250, 24, 6, 400], ['Água mineral 500 ml', '7891000000052', 400, 120, 24, 6, null]] as [$name, $code, $price, $cost, $qty, $min, $staff]) {
            $product = Product::create(['name' => $name, 'barcode' => $code, 'barcode_key' => Barcode::key($code), 'price_cents' => $price, 'cost_cents' => $cost, 'staff_price_cents' => $staff,
                'category_id' => $category[$staff !== null || str_starts_with($name, 'Água') ? 'Bar' : 'Loja']]);
            $stock = StockLedger::lock($product, $unit->id);
            $stock->forceFill(['min_quantity' => $min])->save();
            if ($qty > 0) {
                StockLedger::move($product, $unit->id, StockMovement::ENTRY, $qty, ['unit_cost_cents' => $cost, 'reason' => 'Estoque inicial']);
            }
        }
        // Insumos e ficha técnica (1.16): meia lâmina por atendimento; o creme rende 40 barbas.
        $supply = ['usage' => Product::SUPPLY, 'staff_withdrawal' => Product::FREE, 'category_id' => $category['Insumo']];
        $blade = Product::create(['name' => 'Lâmina de barbear', 'cost_cents' => 25, 'package_units' => 100, 'package_label' => 'Caixa'] + $supply);
        $cream = Product::create(['name' => 'Creme de barbear 400 g', 'cost_cents' => 1800] + $supply);
        $gel = Product::create(['name' => 'Gel fixador 1 kg', 'cost_cents' => 3200] + $supply);
        // 1.20: duas caixas de 100 lâminas a R$ 25,00 cada
        StockLedger::move($blade, $unit->id, StockMovement::ENTRY, 200, ['unit_cost_cents' => 25, 'reason' => 'Estoque inicial'])
            ->forceFill(['package_count' => 2, 'package_units' => 100, 'package_cost_cents' => 2500, 'cost_mode' => 'package'])->save();
        $byName = Service::query()->pluck('id', 'name');
        foreach ([
            'Corte masculino' => [[$blade, 'quantity', 500, null], [$gel, 'yield', null, 60]],
            'Barba' => [[$blade, 'quantity', 500, null], [$cream, 'yield', null, 40]],
            'Corte + Barba' => [[$blade, 'quantity', 1000, null], [$cream, 'yield', null, 40], [$gel, 'yield', null, 60]],
        ] as $service => $kit) {
            foreach ($kit as $position => [$product, $mode, $milli, $yield]) {
                ServiceSupply::create(['service_id' => $byName[$service], 'product_id' => $product->id, 'mode' => $mode, 'quantity_milli' => $milli, 'yield_count' => $yield, 'position' => $position]);
            }
        }
        $context->clear();
    }

    /** Funcionamento, serviços, profissionais, expediente, equipe e clientes de exemplo. */
    private function catalog(Unit $unit): void
    {
        // Seg–sex 09–19, sábado 08–14.
        foreach ([1, 2, 3, 4, 5] as $d) {
            UnitHour::create(['unit_id' => $unit->id, 'weekday' => $d, 'start_min' => 540, 'end_min' => 1140]);
        }
        UnitHour::create(['unit_id' => $unit->id, 'weekday' => 6, 'start_min' => 480, 'end_min' => 840]);

        $services = [];
        foreach ([
            ['Corte masculino', 30, 0, 4500],
            ['Barba', 20, 10, 3500],
            ['Corte + Barba', 50, 10, 7000],
            ['Sobrancelha', 10, 0, 1500],
            ['Pigmentação', 40, 10, 6000],
        ] as [$name, $duration, $buffer, $price]) {
            $service = Service::create(['name' => $name, 'duration_min' => $duration, 'buffer_min' => $buffer, 'price_cents' => $price]);
            $service->units()->attach($unit->id, ['price_cents' => null]);
            $services[] = $service->id;
        }

        $roles = fn (SystemRole $r) => Role::query()->where('key', $r->value)->value('id');
        $member = function (string $name, string $email, SystemRole $role) use ($roles): Membership {
            $user = User::create(['name' => $name, 'email' => $email, 'password' => 'demo12345', 'status' => User::STATUS_ACTIVE]);

            return Membership::create(['user_id' => $user->id, 'role_id' => $roles($role), 'all_units' => true, 'status' => Membership::STATUS_ACTIVE]);
        };
        // Painel Vixforge (S3): conta de demonstração da plataforma, sem vínculo com barbearia.
        $platform = User::create(['name' => 'Equipe Vixforge', 'email' => 'vixforge@demo.barbervix.local', 'password' => 'demo12345', 'status' => User::STATUS_ACTIVE]);
        Tenancy::centralDb()->table('platform_admins')->insert(['user_id' => $platform->id, 'granted_at' => now()]);

        $member('Recepção Demo', 'recepcao@demo.barbervix.local', SystemRole::Cashier);
        $joaoAccess = $member('João Silva', 'joao@demo.barbervix.local', SystemRole::Professional);

        foreach ([['João S.', $joaoAccess->id, [1, 2, 3, 4, 5, 6]], ['Pedro A.', null, [2, 3, 4, 5, 6]], ['Lucas M.', null, [1, 3, 5, 6]]] as [$name, $membershipId, $days]) {
            $pro = Professional::create(['display_name' => $name, 'membership_id' => $membershipId]);
            $pro->units()->attach($unit->id);
            $pro->services()->attach(array_fill_keys($services, ['duration_min' => null]));
            foreach ($days as $d) {
                [$start, $end] = $d === 6 ? [480, 840] : [540, 1140];
                WorkSchedule::create(['professional_id' => $pro->id, 'unit_id' => $unit->id, 'weekday' => $d, 'kind' => 'work', 'start_min' => $start, 'end_min' => $end]);
                if ($d !== 6) {
                    WorkSchedule::create(['professional_id' => $pro->id, 'unit_id' => $unit->id, 'weekday' => $d, 'kind' => 'break', 'start_min' => 720, 'end_min' => 780]);
                }
            }
        }

        foreach (['Carlos Lima' => '27999998888', 'Rafael Souza' => '27988887777', 'Bruno Alves' => null] as $name => $phone) {
            Client::create(['name' => $name, 'phone' => $phone ? Phone::normalize($phone) : null]);
        }
    }
}
