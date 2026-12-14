<?php

declare(strict_types=1);

namespace MethorZ\ProblemDetails\Tests\Fixtures;

use RuntimeException;

/**
 * Exception whose getStatusCode() is not callable from outside the class
 */
final class ProtectedStatusCodeException extends RuntimeException
{
    protected function getStatusCode(): int
    {
        return 404;
    }
}
