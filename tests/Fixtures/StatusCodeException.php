<?php

declare(strict_types=1);

namespace MethorZ\ProblemDetails\Tests\Fixtures;

use RuntimeException;

/**
 * Exception exposing a getStatusCode() method, as many framework HTTP exceptions do
 */
final class StatusCodeException extends RuntimeException
{
    public function __construct(string $message, private readonly int $statusCode)
    {
        parent::__construct($message);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }
}
