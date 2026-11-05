<?php

namespace App\Domain\Providers\Exceptions;

use RuntimeException;

class ProviderException extends RuntimeException
{
    /**
     * @param  ?int  $retryAfterSeconds  set when the provider asked us to back off (rate limit or quota exhausted)
     */
    public function __construct(string $message, public readonly ?int $statusCode = null, public readonly ?int $retryAfterSeconds = null)
    {
        parent::__construct($message);
    }

    public static function invalidResponse(string $reason, ?int $status = null): self
    {
        return new self('Invalid provider response: '.$reason, $status);
    }
}
