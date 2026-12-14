<?php

declare(strict_types=1);

namespace MethorZ\ProblemDetails\Tests\Fixtures;

use RuntimeException;

/**
 * Exception whose getStatusCode() is not callable from outside the class
 */
final class PrivateStatusCodeException extends RuntimeException
{
    private function getStatusCode(): int
    {
        return 404;
    }
}
