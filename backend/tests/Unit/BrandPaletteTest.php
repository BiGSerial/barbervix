<?php

use App\Domain\Branding\BrandPalette;

it('garante contraste AA para qualquer cor escolhida', function (string $color) {
    $p = BrandPalette::from($color);

    expect(BrandPalette::contrast($p['base'], $p['on_base']))->toBeGreaterThanOrEqual(4.5)
        ->and(BrandPalette::contrast($p['text_light'], '#FFFFFF'))->toBeGreaterThanOrEqual(4.5)
        ->and(BrandPalette::contrast($p['text_dark'], '#1A1613'))->toBeGreaterThanOrEqual(4.5);
})->with(['#1F4D3D', '#FFFFFF', '#000000', '#FFD400', '#808080', '#3B82F6', '#E11D48', '#00FF00', '#767676']);

it('preserva a cor quando ela já é legível', function () {
    expect(BrandPalette::from('#8b1e2d')['base'])->toBe('#8B1E2D');
});

it('recusa formato inválido', function () {
    BrandPalette::from('red');
})->throws(InvalidArgumentException::class);
