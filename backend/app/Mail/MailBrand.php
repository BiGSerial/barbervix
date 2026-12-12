<?php

namespace App\Mail;

use App\Actions\Branding\SaveLogo;
use App\Models\Organization;
use Illuminate\Support\Facades\Storage;

/**
 * Marca do e-mail (1.37): BarberVix ou a barbearia (nome, cor e logo). Só valores simples, para o
 * e-mail poder ir para a fila; o logo vai embutido na mensagem (sem link para imagem externa).
 */
final class MailBrand
{
    public function __construct(
        public readonly string $name,
        public readonly string $color,
        public readonly string $onColor,
        public readonly ?string $logoPath = null,
        public readonly bool $platform = true,
        /** 1.38 (U3): de qual barbearia é o e-mail, para contar o consumo. */
        public readonly ?string $organizationId = null,
    ) {}

    public static function platform(): self
    {
        return new self('BarberVix', '#0e0b0a', '#f5e9d3');
    }

    public static function forOrganization(Organization $organization): self
    {
        $branding = $organization->branding();
        $logo = $organization->logo_path !== null && Storage::disk(SaveLogo::DISK)->exists($organization->logo_path)
            ? $organization->logo_path : null;

        return new self($branding['display_name'], $branding['palette']['base'], $branding['palette']['on_base'], $logo, false, $organization->id);
    }

    /** Conteúdo do logo para embutir, ou null (arquivo removido depois do envio entrar na fila). */
    public function logoBytes(): ?string
    {
        if ($this->logoPath === null || ! Storage::disk(SaveLogo::DISK)->exists($this->logoPath)) {
            return null;
        }

        return Storage::disk(SaveLogo::DISK)->get($this->logoPath);
    }
}
