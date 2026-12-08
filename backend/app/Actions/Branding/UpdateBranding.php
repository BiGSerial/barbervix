<?php

namespace App\Actions\Branding;

use App\Audit\AuditLogger;
use App\Domain\Branding\BrandPalette;
use App\Models\Organization;
use Illuminate\Support\Facades\DB;

/** Altera nome de exibição e cor da marca da organização do contexto. */
final class UpdateBranding
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @param  array{display_name?: string|null, brand_color?: string}  $data */
    public function __invoke(Organization $organization, array $data): Organization
    {
        return DB::transaction(function () use ($organization, $data) {
            $org = Organization::query()->lockForUpdate()->findOrFail($organization->id);
            $before = $org->getAttributes();

            if (array_key_exists('display_name', $data)) {
                $name = trim((string) $data['display_name']);
                $org->display_name = $name === '' ? null : $name;
            }
            if (isset($data['brand_color'])) {
                $org->brand_color = BrandPalette::normalize($data['brand_color']);
            }

            $org->save();
            [$old, $new] = AuditLogger::diff($before, $org);
            if ($new !== []) {
                $this->audit->record('organization.branding_updated', $org, $old, $new);
            }

            return $org;
        });
    }
}
