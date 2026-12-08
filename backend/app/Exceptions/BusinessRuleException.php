<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Violação de regra de negócio. Renderizada como
 * {"error": {"code": "...", "message": "...", "fields"?: {...}, "details"?: {...}}}
 * com status 422 (ou o informado).
 */
class BusinessRuleException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 422,
        /** @var array<string, list<string>>|null erros por campo, como na validação */
        public readonly ?array $fields = null,
        /** @var array<string, mixed>|null dados extras para a interface (ex.: cliente já existente) */
        public readonly ?array $details = null,
    ) {
        parent::__construct($message);
    }
}
