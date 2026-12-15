<?php

declare(strict_types=1);

namespace MethorZ\ProblemDetails\Middleware;

use MethorZ\ProblemDetails\Response\ProblemDetails;
use MethorZ\ProblemDetails\Util\ExceptionStatusCode;
use MethorZ\ProblemDetails\Util\HttpStatusText;
use MethorZ\ProblemDetails\Util\UrlRedactor;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Throwable;

use function error_log;
use function get_class;
use function sprintf;

/**
 * PSR-15 error handling middleware with RFC 9457 Problem Details support
 *
 * Features:
 * - RFC 9457 compliant error responses
 * - Environment-aware formatting (dev vs production)
 * - Automatic exception logging
 * - Stack trace in development mode
 * - Custom exception mapping
 * - HTTP status code handling
 *
 * Usage:
 * ```php
 * $middleware = new ErrorHandlerMiddleware(
 *     $responseFactory,
 *     $logger,
 *     isDevelopment: true
 * );
 * ```
 */
final readonly class ErrorHandlerMiddleware implements MiddlewareInterface
{
    /**
     * @param array<class-string<Throwable>, int> $exceptionStatusMap
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ?LoggerInterface $logger = null,
        private bool $isDevelopment = false,
        private array $exceptionStatusMap = [],
    ) {
    }

    /**
     * @throws \JsonException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
    ): ResponseInterface {
        try {
            return $handler->handle($request);
        } catch (Throwable $exception) {
            return $this->handleException($exception, $request);
        }
    }

    /**
     * @throws \JsonException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function handleException(Throwable $exception, ServerRequestInterface $request): ResponseInterface
    {
        // Log the exception
        if ($this->logger !== null) {
            $this->logException($this->logger, $exception, $request);
        }

        // Determine HTTP status code
        $status = $this->determineStatusCode($exception);

        // Create Problem Details response with correct status
        // 5xx messages may leak internals: send a generic detail unless in development mode
        $problem = ProblemDetails::create($status, HttpStatusText::get($status))
            ->withDetail(ProblemDetails::detailFor($status, $exception->getMessage(), $this->isDevelopment));

        // Add trace if in development
        if ($this->isDevelopment) {
            $problem = $problem
                ->withAdditional('trace', $exception->getTraceAsString())
                ->withAdditional('file', $exception->getFile())
                ->withAdditional('line', $exception->getLine());
        }

        // Add request context in development
        if ($this->isDevelopment) {
            $problem = $problem
                ->withAdditional('request_method', $request->getMethod())
                ->withAdditional('request_uri', (string) $request->getUri())
                ->withAdditional('exception_class', get_class($exception));

            // Add previous exception chain
            if ($exception->getPrevious() !== null) {
                $problem = $problem->withAdditional(
                    'previous_exception',
                    $this->formatPreviousException($exception->getPrevious()),
                );
            }
        }

        // Create response
        $response = $this->responseFactory->createResponse($status);

        return $problem->toResponse($response);
    }

    private function determineStatusCode(Throwable $exception): int
    {
        // Check custom exception mapping
        $exceptionClass = get_class($exception);

        if (isset($this->exceptionStatusMap[$exceptionClass])) {
            // Config values are not type-checked at runtime: 600, "404" or 200 must not escape
            return ExceptionStatusCode::normalize($this->exceptionStatusMap[$exceptionClass]);
        }

        // getStatusCode() if present, restricted to 400-599 (otherwise 500)
        return ExceptionStatusCode::fromThrowable($exception);
    }

    /**
     * Logs the exception with secrets removed from URLs
     *
     * The request URI and any URL inside the exception message lose user info,
     * fragment and query values (see UrlRedactor): query strings often carry
     * tokens, signatures or reset codes, and logs must not store them.
     *
     * A logger that throws must not replace the error being handled, so a
     * failure here is reported through error_log() (class name only, as the
     * message of a logger failure may hold connection details) and the original
     * exception still becomes the response.
     */
    private function logException(LoggerInterface $logger, Throwable $exception, ServerRequestInterface $request): void
    {
        try {
            $this->writeLog($logger, $exception, $request);
        } catch (Throwable $loggerFailure) {
            error_log(sprintf(
                'ErrorHandlerMiddleware: logger failed with %s while logging %s',
                get_class($loggerFailure),
                get_class($exception),
            ));
        }
    }

    /**
     * @throws \Psr\Log\InvalidArgumentException
     */
    private function writeLog(LoggerInterface $logger, Throwable $exception, ServerRequestInterface $request): void
    {
        $message = UrlRedactor::redactUrlsInText($exception->getMessage());

        $context = [
            'exception_class' => get_class($exception),
            'exception_message' => $message,
            'exception_code' => $exception->getCode(),
            'exception_file' => $exception->getFile(),
            'exception_line' => $exception->getLine(),
            'request_method' => $request->getMethod(),
            'request_uri' => UrlRedactor::redactUrl((string) $request->getUri()),
        ];

        $level = $this->determineLogLevel($exception);

        $logger->log($level, 'Exception caught: ' . $message, $context);
    }

    private function determineLogLevel(Throwable $exception): string
    {
        $status = $this->determineStatusCode($exception);

        // 4xx errors are typically client errors (warning)
        // 5xx errors are server errors (error)
        return $status >= 500 ? LogLevel::ERROR : LogLevel::WARNING;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatPreviousException(Throwable $exception): array
    {
        $data = [
            'class' => get_class($exception),
            'message' => $exception->getMessage(),
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
        ];

        if ($exception->getPrevious() !== null) {
            $data['previous'] = $this->formatPreviousException($exception->getPrevious());
        }

        return $data;
    }
}
