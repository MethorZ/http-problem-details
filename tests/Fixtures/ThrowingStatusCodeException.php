<?php

declare(strict_types=1);

namespace MethorZ\ProblemDetails\Tests\Fixtures;

use LogicException;
use RuntimeException;

/**
 * Exception whose getStatusCode() fails while the error handler runs
 */
final class ThrowingStatusCodeException extends RuntimeException
{
    public function getStatusCode(): int
    {
        throw new LogicException('Status unavailable');
    }
}
