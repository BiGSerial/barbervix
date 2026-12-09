<?php

use App\Domain\Access\SystemRole;
use App\Domain\Branding\BrandPalette;
use App\Domain\Branding\ThemePresets;
use App\Models\AuditLog;
use App\Models\Organization;

/** Entrega 1.21: temas de fundo, tema da TV e chave de personalização. */
it('todo tema passa no contraste AA nos dois modos, também com a cor da marca como texto (T1–T2)', function () {
    foreach (ThemePresets::keys() as $theme) {
        foreach (['light', 'dark'] as $mode) {
            $t = ThemePresets::tones($theme)[$mode];
            foreach (['bg', 'surface', 'surface_2'] as $bg) {
                expect(BrandPalette::contrast($t['ink'], $t[$bg]))->toBeGreaterThanOrEqual(4.5, "{$theme}/{$mode} ink/{$bg}")
                    ->and(BrandPalette::contrast($t['muted'], $t[$bg]))->toBeGreaterThanOrEqual(4.5, "{$theme}/{$mode} muted/{$bg}");
            }
        }
        foreach (['#8B1E2D', '#1A1512', '#F5E9D3', '#FACC15', '#1E3A8A', '#22C55E'] as $color) {
            $p = BrandPalette::from($color, $theme);
            expect(BrandPalette::contrast($p['text_light'], $p['tones']['light']['surface']))->toBeGreaterThanOrEqual(4.5)
                ->and(BrandPalette::contrast($p['text_dark'], $p['tones']['dark']['surface']))->toBeGreaterThanOrEqual(4.5)
                ->and($p['contrast_on_base'])->toBeGreaterThanOrEqual(4.5);
        }
    }
});

it('proprietário troca o tema e o tema da TV, com prévia e auditoria; valor fora da lista é recusado (T4–T8)', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $this->actingAs($owner)->withHeaders(SPA);
    $this->postJson(api($org, '/branding/preview'), ['brand_color' => '#8B1E2D', 'theme' => 'navy'])->assertOk()
        ->assertJsonPath('data.palette.theme', 'navy')->assertJsonPath('data.palette.tones.dark.bg', '#070C16');

    $this->patchJson(api($org, '/branding'), ['theme' => 'graphite', 'tv_theme' => 'light'])->assertOk()
        ->assertJsonPath('data.palette.theme', 'graphite')->assertJsonPath('data.tv_theme', 'light')
        ->assertJsonPath('data.palette.tones.light.surface', '#FFFFFF');
    $this->getJson('/api/v1/me')->assertJsonPath('data.organizations.0.branding.palette.theme', 'graphite');
    $log = inOrg($org, fn () => AuditLog::query()->where('action', 'organization.branding_updated')->sole());
    expect($log->old_values)->toMatchArray(['theme' => 'classic', 'tv_theme' => 'dark'])->and($log->new_values)->toMatchArray(['theme' => 'graphite', 'tv_theme' => 'light']);

    $this->patchJson(api($org, '/branding'), ['theme' => 'neon'])->assertUnprocessable();
    $this->patchJson(api($org, '/branding'), ['tv_theme' => 'pink'])->assertUnprocessable();
    $this->actingAs(makeMember($org, SystemRole::Manager))->patchJson(api($org, '/branding'), ['theme' => 'wood'])->assertForbidden();
});

it('com a personalização desligada, recusa a troca e usa o Clássico sem apagar a escolha (T6)', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $this->actingAs($owner)->withHeaders(SPA)->patchJson(api($org, '/branding'), ['theme' => 'wood', 'tv_theme' => 'light'])->assertOk();
    Organization::query()->whereKey($org->id)->update(['features' => json_encode(['customization' => false])]);

    $this->patchJson(api($org, '/branding'), ['theme' => 'navy'])->assertForbidden()->assertJsonPath('error.code', 'feature_unavailable');
    $this->getJson(api($org, '/branding'))->assertOk()
        ->assertJsonPath('data.palette.theme', 'classic')->assertJsonPath('data.tv_theme', 'dark')
        ->assertJsonPath('data.saved_theme', 'wood')->assertJsonPath('data.customization', false);
    $this->patchJson(api($org, '/branding'), ['brand_color' => '#1E3A8A'])->assertOk(); // cor da marca continua livre (1.1b)
});
