<?php

namespace App\Domain\Demo;

use App\Actions\Accounting\ManageClosing;
use App\Actions\Agenda\BookAppointment;
use App\Actions\Cash\ManageCash;
use App\Actions\Displays\ManagePromotions;
use App\Actions\Finance\ManageBills;
use App\Actions\Finance\ManageRecurring;
use App\Actions\Fiscal\ManageNfse;
use App\Actions\Fiscal\SaveFiscalEntity;
use App\Actions\Queue\ManageQueue;
use App\Actions\Tabs\ManageTab;
use App\Actions\Units\SaveUnit;
use App\Domain\Access\SystemRole;
use App\Domain\Cash\CashLedger;
use App\Domain\Closing\ClosingScope;
use App\Domain\Counterparties\CounterpartyLinks;
use App\Domain\Fiscal\Nfse\NfseSchema;
use App\Domain\Products\Barcode;
use App\Domain\Products\StockLedger;
use App\Domain\Tabs\TabTotals;
use App\Exceptions\BusinessRuleException;
use App\Models\Appointment;
use App\Models\Bill;
use App\Models\CashSession;
use App\Models\Client;
use App\Models\CommissionRule;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Professional;
use App\Models\Role;
use App\Models\Service;
use App\Models\ServiceSupply;
use App\Models\Station;
use App\Models\StockMovement;
use App\Models\Tab;
use App\Models\Unit;
use App\Models\UnitHour;
use App\Models\User;
use App\Models\Visit;
use App\Models\WorkSchedule;
use App\Support\Contact\Phone;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Cenário da barbearia de demonstração (S4, D5), relativo a "agora", gerado pelas mesmas regras do
 * sistema (agenda, fila, comanda, caixa, comissão, estoque). Só dados fictícios (D9).
 * Espera: barbearia recém-semeada (perfis, categorias e vínculo do dono), contexto e conexão dela.
 */
final class DemoScenario
{
    public const TZ = 'America/Sao_Paulo';

    public const HISTORY_DAYS = 13;

    public const OPEN_MIN = 480;  // 08:00

    public const CLOSE_MIN = 1260; // 21:00

    public const STAFF_PASSWORD = 'demo12345';

    public const STAFF_DOMAIN = 'demo.barbervix.local';

    private const CLIENTS = [
        'Carlos Lima' => '27999998888', 'Rafael Souza' => '27988887777', 'Bruno Alves' => null, 'Diego Ramos' => '27977776666',
        'Marcos Teixeira' => '27966665555', 'Paulo Henrique' => null, 'André Costa' => '27955554444', 'Felipe Moura' => '27944443333',
        'Gustavo Reis' => null, 'Tiago Nunes' => '27933332222', 'Leandro Pires' => '27922221111', 'Vinícius Rocha' => null,
    ];

    private const WALK_INS = ['Ana', 'Jorge', 'Igor', 'Renato', 'Caio', 'Otávio', 'Sérgio', 'Davi'];

    private Unit $unit;

    /** @var array<string, string> nome => id */
    private array $services = [];

    /** @var list<string> */
    private array $professionals = [];

    /** @var list<string> */
    private array $clients = [];

    private Randomizer $rng;

    /** @var array<string, PaymentMethod> tipo => forma */
    private array $methods = [];

    /** @var list<Product> */
    private array $retail = [];

    private CarbonImmutable $now;

    private Membership $reception;

    public function __construct(
        private readonly TenantContext $context,
        private readonly SaveUnit $saveUnit,
        private readonly BookAppointment $book,
        private readonly ManageQueue $queue,
        private readonly ManageTab $tabs,
        private readonly ManageCash $cash,
    ) {}

    public function seed(Organization $organization, User $owner, ?CarbonImmutable $now = null): void
    {
        $this->now = ($now ?? CarbonImmutable::now())->setTimezone(self::TZ)->startOfMinute();
        $previousMutable = Carbon::hasTestNow() ? Carbon::getTestNow() : null;
        $previousImmutable = CarbonImmutable::hasTestNow() ? CarbonImmutable::getTestNow() : null;
        $previousUser = Auth::user();
        $request = request();
        $previousResolver = $request->getUserResolver();
        Auth::setUser($owner); // quem registra (created_by, auditoria): o dono da demonstração
        $request->setUserResolver(fn () => $owner);
        $membership = Membership::query()->withoutGlobalScope('organization')->where('organization_id', $organization->id)
            ->where('user_id', $owner->id)->with(['role', 'units'])->firstOrFail();
        $this->context->set($organization, $membership);
        // gerador próprio: nada mais no processo (bibliotecas, outros testes) mexe na sequência do cenário
        $this->rng = new Randomizer(new Mt19937(20261208));

        try {
            $first = $this->now->subDays(self::HISTORY_DAYS)->setTime(7, 30);
            $this->travel($first);
            $this->catalog();
            for ($d = self::HISTORY_DAYS; $d >= 1; $d--) {
                $this->day($this->now->subDays($d)->startOfDay(), full: true);
            }
            $this->day($this->now->startOfDay(), full: false);
            $this->travel($this->now);
            $this->tomorrow();
            $this->finance($owner);
            $this->erp($owner);
            $this->promotions($owner);
        } finally {
            Carbon::setTestNow($previousMutable); // devolve o relógio como estava (testes congelam o tempo)
            CarbonImmutable::setTestNow($previousImmutable);
            $request->setUserResolver($previousResolver);
            if ($previousUser !== null) {
                Auth::setUser($previousUser);
            } else {
                Auth::forgetUser();
            }
            $this->context->clear();
        }
    }

    /** Financeiro (1.23): gastos fixos desde o mês passado, com as contas do mês passado pagas. */
    private function finance(User $owner): void
    {
        $recurring = app(ManageRecurring::class);
        $start = $this->now->subMonth()->format('Y-m');
        foreach ([
            ['rent', 'Aluguel da loja', 350000, 5, null], ['utilities', 'Energia elétrica', 48000, 15, null],
            ['utilities', 'Internet e telefone', 15000, 10, null], ['services', 'Contador', 40000, 20, null],
            ['staff', 'Salário da recepção', 200000, 5, $this->reception->id],
        ] as [$category, $description, $amount, $day, $membership]) {
            $recurring->create($this->unit, ['category' => $category, 'description' => $description, 'amount_cents' => $amount,
                'due_day' => $day, 'starts_on' => $start, 'membership_id' => $membership], $owner);
        }
        $bills = app(ManageBills::class);
        $bills->create($this->unit, ['category' => 'stock', 'description' => 'Pomadas e lâminas (fornecedor)', 'amount_cents' => 62000,
            'competence' => $this->now->format('Y-m'), 'due_on' => $this->now->addDays(3)->toDateString()], $owner);
        $lastMonth = $this->now->subMonth()->startOfMonth()->toDateString();
        foreach (Bill::query()->where('competence', $lastMonth)->get() as $bill) {
            $paidOn = CarbonImmutable::instance($bill->due_on)->min($this->now)->max($this->now->subDays(ManageBills::MAX_PAID_DAYS_BACK));
            $bills->pay($bill, ['paid_on' => $paidOn->toDateString(), 'method' => $bill->category === 'rent' ? 'boleto' : 'pix'], $owner);
        }
    }

    /**
     * ERP (1.24–1.33), dados fictícios: empresa com CNPJ de exemplo, configuração da NFS-e em
     * homologação, mês passado encerrado (se o checklist deixar) e um rascunho de DPS de hoje.
     */
    private function erp(User $owner): void
    {
        $entity = app(SaveFiscalEntity::class)->save(null, [
            'legal_name' => 'Barbearia Demonstração Ltda', 'trade_name' => 'Barbearia Demonstração', 'cnpj' => '12ABC34501DE35',
            'tax_regime' => 'simples_nacional', 'city' => 'Vitória', 'state' => 'ES', 'city_ibge' => '3205309', 'unit_ids' => [$this->unit->id],
        ]);
        app(ManageNfse::class)->saveProfile($entity, [
            'series' => '900', 'op_simp_nac' => '3', 'reg_ap_trib_sn' => '1', 'reg_esp_trib' => '0', 'national_service_code' => '060101',
            'municipal_service_code' => null, 'service_description' => 'Serviços de barbearia', 'trib_issqn' => '1', 'ret_issqn' => '1', 'iss_rate_bp' => null,
        ]);
        try {
            app(ManageClosing::class)->apply(ClosingScope::for($entity->fresh(), $this->now->subMonth()->format('Y-m')), 'close', 'Mês de demonstração', $owner);
        } catch (BusinessRuleException) {
            // pendências no checklist: o mês fica aberto para mostrar a conferência
        }
        if (NfseSchema::installed()) {
            $tab = Tab::query()->where('status', Tab::PAID)->whereDate('business_date', $this->now->toDateString())->orderBy('number')->first();
            if ($tab !== null) {
                try {
                    app(ManageNfse::class)->prepare($tab);
                } catch (BusinessRuleException) {
                    // comanda sem serviço cobrado: sem rascunho
                }
            }
        }
    }

    /** Promoções do painel da TV (1.35): só texto, sem imagem nem dado pessoal. */
    private function promotions(User $owner): void
    {
        $manage = app(ManagePromotions::class);
        foreach ([
            ['title' => 'Corte + barba', 'body' => 'De segunda a quinta, o combo completo sai mais em conta.', 'highlight' => 'R$ 70,00'],
            ['title' => 'Pomada matte 120 g', 'body' => 'Fixação média e acabamento seco. Peça na recepção.', 'highlight' => '10% off'],
            ['title' => 'Indique um amigo', 'body' => 'Trouxe alguém novo? O próximo acabamento é por nossa conta.', 'highlight' => null],
        ] as $i => $promo) {
            $manage->save(null, $promo + ['unit_id' => null, 'position' => $i, 'ends_on' => $this->now->addDays(30)->toDateString()], $owner);
        }
    }

    /** Unidade aberta todos os dias, equipe, serviços, produtos, insumos e clientes. */
    private function catalog(): void
    {
        $this->unit = ($this->saveUnit)(null, [
            'name' => 'Centro', 'timezone' => self::TZ, 'city' => 'Vitória', 'state' => 'ES',
            'latitude' => -20.3194, 'longitude' => -40.3378, 'checkin_radius_m' => 150,
        ]);
        for ($d = 0; $d <= 6; $d++) {
            UnitHour::create(['unit_id' => $this->unit->id, 'weekday' => $d, 'start_min' => self::OPEN_MIN, 'end_min' => self::CLOSE_MIN]);
        }
        foreach ([['Cadeira 1', 'Salão'], ['Cadeira 2', 'Salão'], ['Cadeira 3', 'Mezanino']] as [$name, $sector]) {
            Station::create(['unit_id' => $this->unit->id, 'name' => $name, 'sector' => $sector]);
        }
        foreach ([['Corte masculino', 30, 0, 4500], ['Barba', 20, 10, 3500], ['Corte + Barba', 50, 10, 7000], ['Sobrancelha', 10, 0, 1500], ['Pigmentação', 40, 10, 6000]] as [$name, $duration, $buffer, $price]) {
            $service = Service::create(['name' => $name, 'duration_min' => $duration, 'buffer_min' => $buffer, 'price_cents' => $price]);
            $service->units()->attach($this->unit->id, ['price_cents' => null]);
            $this->services[$name] = $service->id;
        }
        CommissionRule::create(['type' => 'percent', 'percent_bp' => 4000, 'valid_from' => $this->now->subDays(self::HISTORY_DAYS + 1)->toDateString()]);

        // Equipe: recepção e João com acesso; Pedro e Lucas só no cadastro de profissionais.
        $this->reception = $this->staff('Recepção Demo', 'recepcao', SystemRole::Cashier);
        $joao = $this->staff('João Silva', 'joao', SystemRole::Professional);
        foreach ([['João S.', $joao->id, [720, 780]], ['Pedro A.', null, [780, 840]], ['Lucas M.', null, null]] as [$name, $membershipId, $break]) {
            $pro = Professional::create(['display_name' => $name, 'membership_id' => $membershipId]);
            $pro->units()->attach($this->unit->id);
            CounterpartyLinks::syncProfessional($pro);
            $pro->services()->attach(array_fill_keys(array_values($this->services), ['duration_min' => null]));
            for ($d = 0; $d <= 6; $d++) {
                WorkSchedule::create(['professional_id' => $pro->id, 'unit_id' => $this->unit->id, 'weekday' => $d, 'kind' => 'work', 'start_min' => self::OPEN_MIN, 'end_min' => self::CLOSE_MIN]);
                if ($break !== null) {
                    WorkSchedule::create(['professional_id' => $pro->id, 'unit_id' => $this->unit->id, 'weekday' => $d, 'kind' => 'break', 'start_min' => $break[0], 'end_min' => $break[1]]);
                }
            }
            $this->professionals[] = $pro->id;
        }
        foreach (self::CLIENTS as $name => $phone) {
            $client = Client::create(['name' => $name, 'phone' => $phone ? Phone::normalize($phone) : null]);
            CounterpartyLinks::syncClient($client);
            $this->clients[] = $client->id;
        }

        $category = ProductCategory::query()->pluck('id', 'name'); // Bar, Loja e Insumo
        foreach ([['Pomada matte 120 g', '7891000000014', 3990, 1800, 30, 4, null, 'Loja'], ['Óleo para barba 30 ml', '7891000000021', 4590, 2100, 9, 5, null, 'Loja'],
            ['Shampoo 2 em 1', '7891000000038', 2990, 1200, 0, 3, null, 'Loja'], ['Refrigerante lata 350 ml', '7891000000045', 600, 250, 48, 6, 400, 'Bar'],
            ['Água mineral 500 ml', '7891000000052', 400, 120, 48, 6, null, 'Bar']] as [$name, $code, $price, $cost, $qty, $min, $staff, $cat]) {
            $product = Product::create(['name' => $name, 'barcode' => $code, 'barcode_key' => Barcode::key($code), 'price_cents' => $price,
                'cost_cents' => $cost, 'staff_price_cents' => $staff, 'category_id' => $category[$cat]]);
            StockLedger::lock($product, $this->unit->id)->forceFill(['min_quantity' => $min])->save();
            if ($qty > 0) {
                StockLedger::move($product, $this->unit->id, StockMovement::ENTRY, $qty, ['unit_cost_cents' => $cost, 'reason' => 'Estoque inicial']);
                $this->retail[] = $product;
            }
        }
        $supply = ['usage' => Product::SUPPLY, 'staff_withdrawal' => Product::FREE, 'category_id' => $category['Insumo']];
        $blade = Product::create(['name' => 'Lâmina de barbear', 'cost_cents' => 25, 'package_units' => 100, 'package_label' => 'Caixa'] + $supply);
        $cream = Product::create(['name' => 'Creme de barbear 400 g', 'cost_cents' => 1800] + $supply);
        $gel = Product::create(['name' => 'Gel fixador 1 kg', 'cost_cents' => 3200] + $supply);
        StockLedger::move($blade, $this->unit->id, StockMovement::ENTRY, 200, ['unit_cost_cents' => 25, 'reason' => 'Estoque inicial'])
            ->forceFill(['package_count' => 2, 'package_units' => 100, 'package_cost_cents' => 2500, 'cost_mode' => 'package'])->save();
        foreach ([
            'Corte masculino' => [[$blade, 'quantity', 500, null], [$gel, 'yield', null, 60]],
            'Barba' => [[$blade, 'quantity', 500, null], [$cream, 'yield', null, 40]],
            'Corte + Barba' => [[$blade, 'quantity', 1000, null], [$cream, 'yield', null, 40], [$gel, 'yield', null, 60]],
        ] as $service => $kit) {
            foreach ($kit as $position => [$product, $mode, $milli, $yield]) {
                ServiceSupply::create(['service_id' => $this->services[$service], 'product_id' => $product->id, 'mode' => $mode,
                    'quantity_milli' => $milli, 'yield_count' => $yield, 'position' => $position]);
            }
        }
        foreach (PaymentMethod::query()->where('unit_id', $this->unit->id)->get() as $method) {
            $this->methods[$method->kind] = $method;
        }
    }

    /** Conta de equipe da demonstração (D4): reaproveitada ou criada, com a senha de demonstração. */
    private function staff(string $name, string $local, SystemRole $role): Membership
    {
        $email = $local.'@'.self::STAFF_DOMAIN;
        $user = User::findByEmail($email);
        if ($user === null) {
            $user = User::create(['name' => $name, 'email' => $email, 'password' => self::STAFF_PASSWORD, 'status' => User::STATUS_ACTIVE]);
        } else {
            $user->forceFill(['name' => $name, 'password' => self::STAFF_PASSWORD, 'must_change_password' => false, 'status' => User::STATUS_ACTIVE])->save();
        }

        return Membership::create(['user_id' => $user->id, 'role_id' => Role::query()->where('key', $role->value)->value('id'),
            'all_units' => true, 'status' => Membership::STATUS_ACTIVE]);
    }

    /** Um dia de trabalho: agenda marcada cedo, encaixes ao longo do dia, tudo atendido e pago. */
    private function day(CarbonImmutable $date, bool $full): void
    {
        // hoje: até meia hora atrás, para sobrar um barbeiro livre para quem está na cadeira agora
        $limit = $full ? $date->setTime(21, 0) : $this->now->subMinutes(30);
        $opening = $date->addMinutes(self::OPEN_MIN + 5);
        if (! $full && $opening->greaterThan($this->now)) {
            $opening = $this->now->subMinute(); // antes das 08:00: o caixa de hoje abre agora
        }
        $this->travel($opening->subMinutes(5));
        $session = $this->cash->open($this->unit, 10000);

        // Agenda do dia marcada no começo da manhã.
        $events = [];
        foreach ($this->pick(['09:00', '10:00', '11:00', '14:00', '15:00', '16:30', '17:30', '19:00'], $this->rng->getInt(3, 5)) as $time) {
            $appointment = $this->bookAt($date, $time);
            if ($appointment !== null) {
                $events[] = ['at' => CarbonImmutable::instance($appointment->starts_at)->setTimezone(self::TZ), 'appointment' => $appointment];
            }
        }
        foreach ($this->pick(['09:30', '12:30', '13:30', '18:00', '20:00'], $this->rng->getInt(2, 3)) as $time) {
            $events[] = ['at' => $date->setTimeFromTimeString($time), 'appointment' => null];
        }
        usort($events, fn ($a, $b) => $a['at'] <=> $b['at']);

        $cursor = $opening;
        foreach ($events as $event) {
            $start = $event['at']->max($cursor);
            $duration = $event['appointment'] !== null
                ? (int) CarbonImmutable::instance($event['appointment']->starts_at)->diffInMinutes(CarbonImmutable::instance($event['appointment']->ends_at))
                : 30;
            if ($start->addMinutes($duration + 5)->greaterThan($limit)) {
                continue; // ainda não aconteceu (hoje) ou passaria do fechamento
            }
            $cursor = $this->serve($event['appointment'], $start, $duration);
        }

        if ($full) {
            $this->travel($date->setTime(20, 50));
            $this->closeCash($session);

            return;
        }
        $this->liveNow($cursor);
    }

    /** Atende do check-in ao pagamento; devolve quando terminou. */
    private function serve(?Appointment $appointment, CarbonImmutable $at, int $duration): CarbonImmutable
    {
        try {
            if ($appointment !== null) {
                $this->travel($at->subMinutes($this->rng->getInt(3, 12)));
                $visit = $this->queue->checkIn($appointment, 'reception', (string) Auth::id());
                $professionalId = $appointment->professional_id;
            } else {
                $this->travel($at->subMinutes($this->rng->getInt(5, 15)));
                $visit = $this->walkIn();
                $professionalId = $this->one($this->professionals);
            }
            $this->travel($at);
            $visit = $this->queue->callVisit($visit, $professionalId, (string) Str::uuid7());
            $this->travel($at->addMinutes(2));
            $visit = $this->queue->transition($visit, 'start');
            $tab = Tab::query()->where('visit_id', $visit->id)->firstOrFail();
            if ($this->rng->getInt(1, 100) <= 35 && $this->retail !== []) {
                $product = $this->one($this->retail);
                try {
                    $this->tabs->addItem($tab, $tab->version, ['product_id' => $product->id, 'quantity' => 1]);
                } catch (BusinessRuleException) {
                    // sem estoque: segue sem o produto
                }
            }
            $end = $at->addMinutes(2 + $duration);
            $this->travel($end);
            $this->queue->transition($visit->refresh(), 'finish');
            $this->travel($end->addMinutes(2));
            $this->payTab($tab->refresh());

            return $end->addMinutes(3);
        } catch (BusinessRuleException) {
            return $at; // cenário sempre segue: um atendimento que a regra recusou fica de fora
        }
    }

    private function payTab(Tab $tab): void
    {
        if ($tab->status !== Tab::CLOSED) {
            return;
        }
        $total = TabTotals::of($tab->load('items'))->total;
        $roll = $this->rng->getInt(1, 100);
        $kind = $roll <= 25 ? 'cash' : ($roll <= 65 ? 'pix' : ($roll <= 85 ? 'debit' : 'credit'));
        $method = $this->methods[$kind] ?? $this->methods['pix'];
        $part = ['method_id' => $method->id, 'amount_cents' => $total];
        if ($method->kind === 'cash') {
            $part['received_cents'] = (int) (ceil($total / 1000) * 1000); // nota redonda: tem troco
        }
        $this->cash->pay($tab, $tab->version, (string) Str::uuid7(), [$part]);
    }

    private function closeCash(CashSession $session): void
    {
        $counts = [];
        foreach (CashLedger::expected($session->refresh()) as $row) {
            $counts[$row['method']->id] = ['informed_cents' => $row['expected_cents']];
        }
        $this->cash->close($session, (string) Str::uuid7(), $counts);
    }

    /** Agora (D5/D6): alguém em atendimento, duas pessoas aguardando e o caixa aberto. */
    private function liveNow(CarbonImmutable $cursor): void
    {
        $minute = $this->now->hour * 60 + $this->now->minute;
        if ($minute < self::OPEN_MIN + 30 || $minute > self::CLOSE_MIN - 20) {
            return; // fora do horário: sem fila
        }
        try {
            if ($cursor->lessThanOrEqualTo($this->now->subMinutes(25))) {
                $this->travel($this->now->subMinutes(25));
                $visit = $this->walkIn();
                $this->travel($this->now->subMinutes(20));
                $visit = $this->queue->callVisit($visit, $this->professionals[0], (string) Str::uuid7());
                $this->travel($this->now->subMinutes(18));
                $this->queue->transition($visit, 'start');
            }
            $this->travel($this->now->subMinutes(12));
            $this->walkIn();
            $this->travel($this->now->subMinutes(4));
            $this->walkIn($this->professionals[1]);
        } catch (BusinessRuleException) {
            // fila encerrada ou outra regra: a demonstração segue sem esses encaixes
        }
    }

    private function tomorrow(): void
    {
        $date = $this->now->addDay()->startOfDay();
        foreach (['09:00', '10:30', '14:00', '16:00', '18:30'] as $time) {
            $this->bookAt($date, $time);
        }
    }

    private function bookAt(CarbonImmutable $date, string $time): ?Appointment
    {
        $names = array_keys($this->services);
        $weights = ['Corte masculino' => 40, 'Barba' => 20, 'Corte + Barba' => 30, 'Sobrancelha' => 5, 'Pigmentação' => 5];
        $roll = $this->rng->getInt(1, 100);
        $service = $names[0];
        foreach ($weights as $name => $weight) {
            $roll -= $weight;
            if ($roll <= 0) {
                $service = $name;
                break;
            }
        }
        try {
            return $this->book->create([
                'unit_id' => $this->unit->id, 'client_id' => $this->one($this->clients),
                'service_ids' => [$this->services[$service]], 'date' => $date->toDateString(), 'time' => $time,
                'professional_id' => $this->one($this->professionals),
            ], (string) Auth::id());
        } catch (BusinessRuleException) {
            return null; // horário ocupado: fica sem esse agendamento
        }
    }

    private function walkIn(?string $professionalId = null): Visit
    {
        $known = $this->rng->getInt(1, 100) <= 40;
        $services = [$this->one(['Corte masculino', 'Barba', 'Corte + Barba'])];

        return $this->queue->walkIn($this->unit, array_filter([
            'client_id' => $known ? $this->one($this->clients) : null,
            'name' => $known ? null : $this->one(self::WALK_INS),
            'service_ids' => array_map(fn (string $s) => $this->services[$s], $services),
            'professional_id' => $professionalId,
        ]), (string) Auth::id());
    }

    /**
     * @param  list<string>  $options
     * @return list<string>
     */
    private function pick(array $options, int $count): array
    {
        if ($options === []) {
            return [];
        }
        $keys = $this->rng->pickArrayKeys($options, max(1, min($count, count($options))));

        return array_map(fn ($k) => $options[$k], $keys);
    }

    /**
     * @template T
     *
     * @param  array<array-key, T>  $options
     * @return T
     */
    private function one(array $options): mixed
    {
        if ($options === []) {
            throw new \LogicException('Lista vazia no cenário de demonstração.');
        }

        return $options[$this->rng->pickArrayKeys($options, 1)[0]];
    }

    private function travel(CarbonImmutable $at): void
    {
        Carbon::setTestNow(Carbon::instance($at->toMutable()));
        CarbonImmutable::setTestNow($at);
    }
}
