<?php

declare(strict_types=1);

namespace MethorZ\ProblemDetails\Util;

use Throwable;

use function is_callable;
use function is_int;

/**
 * Resolves the HTTP error status for an exception
 *
 * Reads getStatusCode() when the exception provides it as a callable method.
 * Values outside the HTTP error range (400-599) and non-integers fall back to
 * 500, so an exception can never turn an error into a success or redirect
 * response, or crash the PSR-7 factory inside the error handler.
 *
 * @internal
 */
final class ExceptionStatusCode
{
    private const int MIN_ERROR_STATUS = 400;
    private const int MAX_ERROR_STATUS = 599;
    private const int DEFAULT_STATUS = 500;

    public static function fromThrowable(Throwable $exception): int
    {
        // is_callable respects visibility: a private or protected getStatusCode() is ignored
        $getStatusCode = [$exception, 'getStatusCode'];

        if (!is_callable($getStatusCode)) {
            return self::DEFAULT_STATUS;
        }

        try {
            $status = $getStatusCode();
        } catch (Throwable) {
            // A failing status accessor must not break error handling; the original exception is still reported
            return self::DEFAULT_STATUS;
        }

        return self::normalize($status);
    }

    /**
     * Any value that is not an int within 400-599 becomes 500
     */
    public static function normalize(mixed $status): int
    {
        if (!is_int($status) || $status < self::MIN_ERROR_STATUS || $status > self::MAX_ERROR_STATUS) {
            return self::DEFAULT_STATUS;
        }

        return $status;
    }
}
