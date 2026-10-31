<?php

namespace App\Domain\Providers\Exceptions;

use RuntimeException;

class ProviderException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $statusCode = null)
    {
        parent::__construct($message);
    }

    public static function invalidResponse(string $reason, ?int $status = null): self
    {
        return new self('Invalid provider response: '.$reason, $status);
    }
}
