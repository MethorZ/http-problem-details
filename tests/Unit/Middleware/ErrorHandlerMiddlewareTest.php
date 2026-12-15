<?php

declare(strict_types=1);

namespace MethorZ\ProblemDetails\Tests\Unit\Middleware;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use MethorZ\ProblemDetails\Middleware\ErrorHandlerMiddleware;
use MethorZ\ProblemDetails\Response\ProblemDetails;
use MethorZ\ProblemDetails\Tests\Fixtures\PrivateStatusCodeException;
use MethorZ\ProblemDetails\Tests\Fixtures\ProtectedStatusCodeException;
use MethorZ\ProblemDetails\Tests\Fixtures\StatusCodeException;
use MethorZ\ProblemDetails\Tests\Fixtures\ThrowingStatusCodeException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

final class ErrorHandlerMiddlewareTest extends TestCase
{
    public function testPassesThroughSuccessfulResponse(): void
    {
        $middleware = new ErrorHandlerMiddleware(new Psr17Factory());
        $request = new ServerRequest('GET', '/test');
        $expectedResponse = (new Psr17Factory())->createResponse(200);

        $handler = $this->createHandler($expectedResponse);

        $result = $middleware->process($request, $handler);

        $this->assertSame(200, $result->getStatusCode());
    }

    public function testCatchesExceptionAndReturns500(): void
    {
        $middleware = new ErrorHandlerMiddleware(new Psr17Factory());
        $request = new ServerRequest('GET', '/test');
        $handler = $this->createThrowingHandler(new \RuntimeException('Test error'));

        $result = $middleware->process($request, $handler);

        $this->assertSame(500, $result->getStatusCode());
        $this->assertSame('application/problem+json', $result->getHeaderLine('Content-Type'));
    }

    public function testIncludesExceptionMessageInResponse(): void
    {
        $middleware = new ErrorHandlerMiddleware(new Psr17Factory(), isDevelopment: true);
        $request = new ServerRequest('GET', '/test');
        $handler = $this->createThrowingHandler(new \RuntimeException('Custom error message'));

        $result = $middleware->process($request, $handler);

        $body = (string) $result->getBody();
        /** @var array<string, mixed> $data */
        $data = json_decode($body, true);

        $this->assertArrayHasKey('detail', $data);
        $this->assertSame('Custom error message', $data['detail']);
    }

    public function testLogsExceptionWhenLoggerProvided(): void
    {
        $mockLogger = $this->createMock(LoggerInterface::class);
        $mockLogger->expects($this->once())
            ->method('log')
            ->with(
                $this->equalTo('error'),
                $this->stringContains('Test error'),
                $this->callback(function (array $context): bool {
                    $this->assertArrayHasKey('exception_class', $context);
                    $this->assertArrayHasKey('exception_message', $context);
                    $this->assertArrayHasKey('request_method', $context);

                    return true;
                }),
            );

        $middleware = new ErrorHandlerMiddleware(new Psr17Factory(), $mockLogger);
        $request = new ServerRequest('GET', '/test');
        $handler = $this->createThrowingHandler(new \RuntimeException('Test error'));

        $middleware->process($request, $handler);
    }

    public function testThrowingLoggerDoesNotMaskOriginalError(): void
    {
        $logFile = tempnam(sys_get_temp_dir(), 'problem-details-log');
        $this->assertIsString($logFile);
        $previousErrorLog = ini_set('error_log', $logFile);

        try {
            $logger = $this->createMock(LoggerInterface::class);
            $logger->expects($this->once())
                ->method('log')
                ->willThrowException(new \RuntimeException('Log backend unreachable: secret-dsn'));

            $middleware = new ErrorHandlerMiddleware(new Psr17Factory(), $logger);
            $handler = $this->createThrowingHandler(new \DomainException('Original failure'));

            $result = $middleware->process(new ServerRequest('GET', '/test'), $handler);

            $this->assertSame(500, $result->getStatusCode());
            $this->assertSame('application/problem+json', $result->getHeaderLine('Content-Type'));
            $fallback = (string) file_get_contents($logFile);
            $this->assertStringContainsString('RuntimeException', $fallback);
            $this->assertStringNotContainsString('secret-dsn', $fallback);
        } finally {
            ini_set('error_log', $previousErrorLog === false ? '' : $previousErrorLog);
            unlink($logFile);
        }
    }

    public function testThrowingLoggerKeepsOriginalClientErrorStatus(): void
    {
        $logFile = tempnam(sys_get_temp_dir(), 'problem-details-log');
        $this->assertIsString($logFile);
        $previousErrorLog = ini_set('error_log', $logFile);

        try {
            $logger = $this->createStub(LoggerInterface::class);
            $logger->method('log')->willThrowException(new \TypeError('logger broke'));

            $middleware = new ErrorHandlerMiddleware(
                new Psr17Factory(),
                $logger,
                exceptionStatusMap: [\InvalidArgumentException::class => 422],
            );
            $handler = $this->createThrowingHandler(new \InvalidArgumentException('Bad input'));

            $result = $middleware->process(new ServerRequest('POST', '/test'), $handler);

            $this->assertSame(422, $result->getStatusCode());
            $this->assertSame('Bad input', $this->decode((string) $result->getBody())['detail']);
        } finally {
            ini_set('error_log', $previousErrorLog === false ? '' : $previousErrorLog);
            unlink($logFile);
        }
    }

    public function testDevelopmentModeIncludesStackTrace(): void
    {
        $middleware = new ErrorHandlerMiddleware(
            new Psr17Factory(),
            isDevelopment: true,
        );

        $request = new ServerRequest('GET', '/test');
        $handler = $this->createThrowingHandler(new \RuntimeException('Test error'));

        $result = $middleware->process($request, $handler);
        $body = (string) $result->getBody();
        /** @var array<string, mixed> $data */
        $data = json_decode($body, true);

        $this->assertArrayHasKey('trace', $data);
        $this->assertArrayHasKey('file', $data);
        $this->assertArrayHasKey('line', $data);
        $this->assertArrayHasKey('exception_class', $data);
    }

    public function testProductionModeExcludesStackTrace(): void
    {
        $middleware = new ErrorHandlerMiddleware(
            new Psr17Factory(),
            isDevelopment: false,
        );

        $request = new ServerRequest('GET', '/test');
        $handler = $this->createThrowingHandler(new \RuntimeException('Test error'));

        $result = $middleware->process($request, $handler);
        $body = (string) $result->getBody();
        /** @var array<string, mixed> $data */
        $data = json_decode($body, true);

        $this->assertArrayNotHasKey('trace', $data);
        $this->assertArrayNotHasKey('file', $data);
        $this->assertArrayNotHasKey('line', $data);
        $this->assertArrayNotHasKey('exception_class', $data);
    }

    public function testUsesCustomExceptionStatusMap(): void
    {
        $middleware = new ErrorHandlerMiddleware(
            new Psr17Factory(),
            exceptionStatusMap: [
                \InvalidArgumentException::class => 400,
            ],
        );

        $request = new ServerRequest('GET', '/test');
        $handler = $this->createThrowingHandler(new \InvalidArgumentException('Bad input'));

        $result = $middleware->process($request, $handler);

        $this->assertSame(400, $result->getStatusCode());
    }

    public function testHandlesPreviousExceptionChain(): void
    {
        $middleware = new ErrorHandlerMiddleware(
            new Psr17Factory(),
            isDevelopment: true,
        );

        $previous = new \RuntimeException('Root cause');
        $exception = new \RuntimeException('Main error', 0, $previous);

        $request = new ServerRequest('GET', '/test');
        $handler = $this->createThrowingHandler($exception);

        $result = $middleware->process($request, $handler);
        $body = (string) $result->getBody();
        /** @var array<string, mixed> $data */
        $data = json_decode($body, true);

        $this->assertArrayHasKey('previous_exception', $data);
        $this->assertIsArray($data['previous_exception']);
        $this->assertArrayHasKey('message', $data['previous_exception']);
        $this->assertSame('Root cause', $data['previous_exception']['message']);
    }

    public function testLogs4xxAsWarningAnd5xxAsError(): void
    {
        $mockLogger = $this->createMock(LoggerInterface::class);

        // 4xx should log as warning
        $mockLogger->expects($this->once())
            ->method('log')
            ->with('warning');

        $middleware = new ErrorHandlerMiddleware(
            new Psr17Factory(),
            $mockLogger,
            exceptionStatusMap: [
                \InvalidArgumentException::class => 400,
            ],
        );

        $request = new ServerRequest('GET', '/test');
        $handler = $this->createThrowingHandler(new \InvalidArgumentException('Bad request'));

        $middleware->process($request, $handler);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \JsonException
     * @throws \RuntimeException
     */
    public function testProductionModeHidesServerErrorMessage(): void
    {
        $middleware = new ErrorHandlerMiddleware(new Psr17Factory());
        $request = new ServerRequest('GET', '/test');
        $handler = $this->createThrowingHandler(new \RuntimeException('SQLSTATE[28000] password=hunter2'));

        $result = $middleware->process($request, $handler);
        $body = (string) $result->getBody();
        $data = $this->decode($body);

        $this->assertSame(500, $result->getStatusCode());
        $this->assertSame(ProblemDetails::GENERIC_SERVER_ERROR_DETAIL, $data['detail']);
        $this->assertStringNotContainsString('hunter2', $body);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \JsonException
     * @throws \RuntimeException
     */
    public function testProductionModeKeepsClientErrorMessage(): void
    {
        $middleware = new ErrorHandlerMiddleware(
            new Psr17Factory(),
            exceptionStatusMap: [
                \InvalidArgumentException::class => 422,
            ],
        );
        $request = new ServerRequest('GET', '/test');
        $handler = $this->createThrowingHandler(new \InvalidArgumentException('Email is required'));

        $result = $middleware->process($request, $handler);
        $data = $this->decode((string) $result->getBody());

        $this->assertSame(422, $result->getStatusCode());
        $this->assertSame('Email is required', $data['detail']);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \JsonException
     * @throws \RuntimeException
     */
    #[DataProvider('statusCodeProvider')]
    public function testUsesStatusCodeFromExceptionWithinErrorRange(int $exceptionStatus, int $expectedStatus): void
    {
        $middleware = new ErrorHandlerMiddleware(new Psr17Factory());
        $request = new ServerRequest('GET', '/test');
        $handler = $this->createThrowingHandler(new StatusCodeException('Status error', $exceptionStatus));

        $result = $middleware->process($request, $handler);
        $data = $this->decode((string) $result->getBody());

        $this->assertSame($expectedStatus, $result->getStatusCode());
        $this->assertSame($expectedStatus, $data['status']);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function statusCodeProvider(): iterable
    {
        yield 'client error kept' => [404, 404];
        yield 'lowest client error kept' => [400, 400];
        yield 'highest server error kept' => [599, 599];
        yield 'success status replaced' => [200, 500];
        yield 'redirect status replaced' => [302, 500];
        yield 'zero replaced' => [0, 500];
        yield 'negative replaced' => [-1, 500];
        yield 'above range replaced' => [600, 500];
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \JsonException
     * @throws \RuntimeException
     */
    #[DataProvider('mappedStatusProvider')]
    public function testNormalizesExceptionMapStatus(mixed $mappedStatus, int $expectedStatus): void
    {
        /** @var array<class-string<\Throwable>, int> $map Deliberately unchecked config values */
        $map = [\DomainException::class => $mappedStatus];
        $middleware = new ErrorHandlerMiddleware(new Psr17Factory(), exceptionStatusMap: $map);
        $request = new ServerRequest('GET', '/test');
        $handler = $this->createThrowingHandler(new \DomainException('Internal secret'));

        $result = $middleware->process($request, $handler);
        $body = (string) $result->getBody();

        $this->assertSame($expectedStatus, $result->getStatusCode());

        if ($expectedStatus >= 500) {
            $this->assertStringNotContainsString('Internal secret', $body);
        }
    }

    /**
     * @return iterable<string, array{mixed, int}>
     */
    public static function mappedStatusProvider(): iterable
    {
        yield 'client error kept' => [404, 404];
        yield 'success replaced' => [200, 500];
        yield 'above range replaced' => [600, 500];
        yield 'zero replaced' => [0, 500];
        yield 'numeric string replaced' => ['404', 500];
        yield 'null replaced' => [null, 500];
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \JsonException
     * @throws \RuntimeException
     */
    #[DataProvider('hiddenStatusMethodProvider')]
    public function testIgnoresStatusCodeMethodThatCannotBeCalled(\Throwable $exception): void
    {
        $middleware = new ErrorHandlerMiddleware(new Psr17Factory());
        $request = new ServerRequest('GET', '/test');

        $result = $middleware->process($request, $this->createThrowingHandler($exception));

        $this->assertSame(500, $result->getStatusCode());
    }

    /**
     * @return iterable<string, array{\Throwable}>
     */
    public static function hiddenStatusMethodProvider(): iterable
    {
        yield 'private method' => [new PrivateStatusCodeException('Hidden')];
        yield 'protected method' => [new ProtectedStatusCodeException('Hidden')];
        yield 'method that throws' => [new ThrowingStatusCodeException('Broken')];
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \JsonException
     * @throws \RuntimeException
     */
    public function testInvalidUtf8ExceptionMessageStillProducesResponse(): void
    {
        $middleware = new ErrorHandlerMiddleware(
            new Psr17Factory(),
            exceptionStatusMap: [
                \InvalidArgumentException::class => 400,
            ],
        );
        $request = new ServerRequest('GET', '/test');
        $handler = $this->createThrowingHandler(new \InvalidArgumentException("Invalid name \xB1\x31"));

        $result = $middleware->process($request, $handler);
        $data = $this->decode((string) $result->getBody());

        $this->assertSame(400, $result->getStatusCode());
        $this->assertSame("Invalid name \u{FFFD}1", $data['detail']);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \JsonException
     * @throws \RuntimeException
     * @throws \PHPUnit\Event\NoPreviousThrowableException
     */
    public function testRedactsQueryStringAndUserInfoInLoggedUri(): void
    {
        $loggedUri = null;
        $mockLogger = $this->createMock(LoggerInterface::class);
        $mockLogger->expects($this->once())
            ->method('log')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->callback(static function (array $context) use (&$loggedUri): bool {
                    $loggedUri = $context['request_uri'] ?? null;

                    return true;
                }),
            );

        $middleware = new ErrorHandlerMiddleware(new Psr17Factory(), $mockLogger);
        $request = new ServerRequest(
            'GET',
            'https://user:s3cret@api.example.com/reset'
                . '?token=abc123&page=2&eyJhbGciOi&c2VjcmV0==&empty=&=orphan#frag-secret',
        );
        $handler = $this->createThrowingHandler(new \RuntimeException('Test error'));

        $middleware->process($request, $handler);

        $this->assertSame(
            'https://api.example.com/reset?token=REDACTED&page=REDACTED&REDACTED&REDACTED&REDACTED&REDACTED',
            $loggedUri,
        );
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \JsonException
     * @throws \RuntimeException
     * @throws \PHPUnit\Event\NoPreviousThrowableException
     */
    public function testRedactsUrlsInLoggedExceptionMessage(): void
    {
        $loggedMessage = null;
        $loggedContextMessage = null;
        $mockLogger = $this->createMock(LoggerInterface::class);
        $mockLogger->expects($this->once())
            ->method('log')
            ->with(
                $this->anything(),
                $this->callback(static function (string $message) use (&$loggedMessage): bool {
                    $loggedMessage = $message;

                    return true;
                }),
                $this->callback(static function (array $context) use (&$loggedContextMessage): bool {
                    $loggedContextMessage = $context['exception_message'] ?? null;

                    return true;
                }),
            );

        $middleware = new ErrorHandlerMiddleware(new Psr17Factory(), $mockLogger);
        $handler = $this->createThrowingHandler(new \RuntimeException(
            'Upstream https://svc:pw@api.example.com/v1?api_key=abc123&x=1#f failed.',
        ));

        $middleware->process(new ServerRequest('GET', '/test'), $handler);

        $expected = 'Upstream https://api.example.com/v1?api_key=REDACTED&x=REDACTED failed.';
        $this->assertSame($expected, $loggedContextMessage);
        $this->assertSame('Exception caught: ' . $expected, $loggedMessage);
    }

    /**
     * @return array<string, mixed>
     * @throws \JsonException
     */
    private function decode(string $body): array
    {
        $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }

    private function createHandler(ResponseInterface $response): RequestHandlerInterface
    {
        return new class ($response) implements RequestHandlerInterface {
            public function __construct(private ResponseInterface $response)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };
    }

    private function createThrowingHandler(\Throwable $exception): RequestHandlerInterface
    {
        return new class ($exception) implements RequestHandlerInterface {
            public function __construct(private \Throwable $exception)
            {
            }

            public function handle(ServerRequestInterface $request): never
            {
                throw $this->exception;
            }
        };
    }
}
