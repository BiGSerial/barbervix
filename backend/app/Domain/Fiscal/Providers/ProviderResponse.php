<?php

namespace App\Domain\Fiscal\Providers;

/**
 * Resposta normalizada de uma chamada ao Sistema Nacional.
 * outcome: ok | rejected (recusa definitiva, com códigos) | not_found | unknown (sem resposta
 * confiável: tempo esgotado, 5xx, corpo ilegível; o resultado precisa ser consultado) | error
 * (falha de configuração/autenticação que não mudou nada no governo).
 */
final class ProviderResponse
{
    /**
     * @param  array<string, mixed>  $data
     * @param  list<array{code: string, message: string}>  $errors
     * @param  list<array{code: string, message: string}>  $alerts
     */
    public function __construct(
        public readonly string $outcome,
        public readonly ?int $httpStatus,
        public readonly array $data = [],
        public readonly array $errors = [],
        public readonly array $alerts = [],
    ) {}

    public function ok(): bool
    {
        return $this->outcome === 'ok';
    }

    public function codes(): string
    {
        return implode(',', array_map(fn ($e) => $e['code'], $this->errors));
    }

    /** @return array{code: string, message: string}|null */
    public function firstError(): ?array
    {
        return $this->errors[0] ?? null;
    }
}
