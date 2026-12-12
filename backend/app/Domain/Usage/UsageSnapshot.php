<?php

namespace App\Domain\Usage;

use App\Models\Organization;
use App\Models\Professional;
use App\Models\Unit;
use App\Support\PrivateStorage;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantDatabase;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Retrato diário de uma barbearia (1.38, U4–U6): armazenamento, banco e uso do produto. Só contagens. */
final class UsageSnapshot
{
    /** Pastas da barbearia no disco privado (U4). Fotos de perfil das pessoas são da conta delas. */
    private const FOLDERS = ['branding', 'client-photos', 'promotions', 'documents'];

    /** @return array{storage_bytes: int, database_bytes: int|null, units: int, professionals: int, appointments_month: int, tabs_closed_month: int} */
    public static function take(Organization $organization, CarbonImmutable $today): array
    {
        $storage = 0;
        $fs = PrivateStorage::disk();
        foreach (self::FOLDERS as $folder) {
            foreach ($fs->allFiles($folder.'/'.$organization->id) as $file) {
                $storage += $fs->size($file);
            }
        }
        $database = null;
        if (Tenancy::enabled()) {
            $row = Tenancy::centralDb()->selectOne('SELECT pg_database_size(?) AS bytes', [TenantDatabase::nameFor($organization)]);
            $database = $row === null ? null : (int) $row->bytes;
        }
        $monthStart = $today->startOfMonth()->utc();
        $counts = Tenancy::run($organization, fn () => app(TenantContext::class)->withoutTenancy(fn () => [
            'units' => DB::table('units')->where('organization_id', $organization->id)->where('status', Unit::STATUS_ACTIVE)->count(),
            'professionals' => DB::table('professionals')->where('organization_id', $organization->id)->where('status', Professional::STATUS_ACTIVE)->count(),
            'appointments_month' => DB::table('appointments')->where('organization_id', $organization->id)->where('starts_at', '>=', $monthStart)->count(),
            'tabs_closed_month' => DB::table('tabs')->where('organization_id', $organization->id)->whereNotNull('closed_at')->where('closed_at', '>=', $monthStart)->count(),
        ]));

        return ['storage_bytes' => $storage, 'database_bytes' => $database, ...$counts];
    }
}
