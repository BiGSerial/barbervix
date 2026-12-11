<?php

namespace App\Domain\Closing;

use App\Domain\Access\Permission;
use App\Mail\ClosingAvailableMail;
use App\Models\Membership;
use App\Models\User;
use App\Support\Links;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Avisa por e-mail os contadores com acesso à empresa quando o mês é disponibilizado (1.30).
 * Sem anexos, sem dados pessoais; envio depois do commit; falha não desfaz a disponibilização.
 */
final class ClosingNotifier
{
    public function __construct(private readonly TenantContext $context) {}

    public function delivered(ClosingScope $scope): void
    {
        $organization = $this->context->organization();
        $orgName = $organization->publicName();
        DB::afterCommit(function () use ($scope, $orgName, $organization) {
            $members = Membership::query()->with(['role', 'units'])->where('status', Membership::STATUS_ACTIVE)->get()
                ->filter(fn (Membership $m) => $m->hasPermission(Permission::AccountingReview)
                    && ($m->all_units || array_diff($scope->unitIds(), $m->units->pluck('id')->all()) === []));
            if ($members->isEmpty()) {
                return;
            }
            // e-mail fica só no cadastro central (ADR-0008); o espelho da barbearia não tem e-mail
            $users = User::on(Tenancy::central())->whereKey($members->pluck('user_id')->all())->get();
            $link = Links::site($organization, '/contabilidade'); // H5
            foreach ($users as $user) {
                try {
                    Mail::to($user->email)->send(new ClosingAvailableMail($orgName, $scope->label(), $scope->month->format('m/Y'), $link));
                } catch (Throwable $e) {
                    Log::warning('Falha ao avisar contador.', ['user_id' => $user->id, 'exception' => $e::class]);
                }
            }
        });
    }
}
