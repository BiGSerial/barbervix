<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Violação de regra de negócio. Renderizada como
 * {"error": {"code": "...", "message": "..."}} com status 422 (ou o informado).
 */
class BusinessRuleException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 422,
    ) {
        parent::__construct($message);
    }
}
