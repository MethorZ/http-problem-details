<?php

declare(strict_types=1);

namespace MethorZ\ProblemDetails\Tests\Unit\Integration\Mezzio;

use MethorZ\ProblemDetails\Integration\Mezzio\ConfigProvider;
use MethorZ\ProblemDetails\Middleware\ErrorHandlerMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class ConfigProviderTest extends TestCase
{
    /**
     * @throws \InvalidArgumentException
     * @throws \JsonException
     * @throws \RuntimeException
     */
    #[DataProvider('debugValueProvider')]
    public function testDevelopmentModeRequiresDebugToBeTrue(mixed $debug, bool $expectTrace): void
    {
        $middleware = $this->createMiddleware(['debug' => $debug]);

        $data = $this->processThrowing($middleware);

        $this->assertSame($expectTrace, array_key_exists('trace', $data));
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function debugValueProvider(): iterable
    {
        yield 'bool true' => [true, true];
        yield 'bool false' => [false, false];
        yield 'string false' => ['false', false];
        yield 'string true' => ['true', false];
        yield 'string zero' => ['0', false];
        yield 'int one' => [1, false];
        yield 'null' => [null, false];
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \JsonException
     * @throws \RuntimeException
     */
    public function testMissingDebugKeyDisablesDevelopmentMode(): void
    {
        $middleware = $this->createMiddleware([]);

        $data = $this->processThrowing($middleware);

        $this->assertArrayNotHasKey('trace', $data);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function createMiddleware(array $config): ErrorHandlerMiddleware
    {
        $factories = (new ConfigProvider())->getDependencies()['factories'];
        $factory = $factories[ErrorHandlerMiddleware::class];

        $container = new class ($config) implements ContainerInterface {
            /**
             * @param array<string, mixed> $config
             */
            public function __construct(private array $config)
            {
            }

            public function get(string $id): mixed
            {
                return match ($id) {
                    'config' => $this->config,
                    ResponseFactoryInterface::class => new Psr17Factory(),
                    default => throw new class ($id) extends \RuntimeException implements NotFoundExceptionInterface {
                    },
                };
            }

            public function has(string $id): bool
            {
                return $id === 'config' || $id === ResponseFactoryInterface::class;
            }
        };

        $middleware = $factory($container);
        $this->assertInstanceOf(ErrorHandlerMiddleware::class, $middleware);

        return $middleware;
    }

    /**
     * @return array<string, mixed>
     * @throws \InvalidArgumentException
     * @throws \JsonException
     * @throws \RuntimeException
     */
    private function processThrowing(ErrorHandlerMiddleware $middleware): array
    {
        $handler = new class implements RequestHandlerInterface {
            /**
             * @throws \RuntimeException
             */
            public function handle(ServerRequestInterface $request): never
            {
                throw new \RuntimeException('Boom');
            }
        };

        $response = $middleware->process(new ServerRequest('GET', '/test'), $handler);
        $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }
}
