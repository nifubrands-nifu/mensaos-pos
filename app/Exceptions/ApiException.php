<?php

namespace App\Exceptions;

use RuntimeException;

/** A business-rule refusal with a machine-readable code: rendered as { ok:false, error, code, ...extra } under /api. */
class ApiException extends RuntimeException
{
    /** @param array<string, mixed> $extra */
    public function __construct(string $message, public readonly string $errorCode, public readonly int $status = 422, public readonly array $extra = [])
    {
        parent::__construct($message);
    }

    /** @return array<string, mixed> */
    public function body(): array
    {
        return ['ok' => false, 'error' => $this->getMessage(), 'code' => $this->errorCode] + $this->extra;
    }
}
