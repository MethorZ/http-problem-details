<?php

declare(strict_types=1);

namespace MethorZ\ProblemDetails\Tests\Unit\Response;

use Nyholm\Psr7\Response;
use MethorZ\ProblemDetails\Response\ProblemDetails;
use MethorZ\ProblemDetails\Tests\Fixtures\StatusCodeException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProblemDetailsTest extends TestCase
{
    public function testCreatesBasicProblemDetails(): void
    {
        $problem = ProblemDetails::create(404, 'Not Found');
        $array = $problem->toArray();

        $this->assertSame(404, $array['status']);
        $this->assertSame('Not Found', $array['title']);
        $this->assertSame('about:blank', $array['type']);
    }

    public function testAddsTypeToProblemDetails(): void
    {
        $problem = ProblemDetails::create(404, 'Not Found')
            ->withType('https://api.example.com/errors/not-found');

        $array = $problem->toArray();

        $this->assertSame('https://api.example.com/errors/not-found', $array['type']);
    }

    public function testAddsDetailToProblemDetails(): void
    {
        $problem = ProblemDetails::create(404, 'Not Found')
            ->withDetail('User with ID 123 not found');

        $array = $problem->toArray();

        $this->assertSame('User with ID 123 not found', $array['detail']);
    }

    public function testAddsInstanceToProblemDetails(): void
    {
        $problem = ProblemDetails::create(404, 'Not Found')
            ->withInstance('/api/users/123');

        $array = $problem->toArray();

        $this->assertSame('/api/users/123', $array['instance']);
    }

    public function testAddsAdditionalProperties(): void
    {
        $problem = ProblemDetails::create(400, 'Bad Request')
            ->withAdditional('field', 'email')
            ->withAdditional('reason', 'Invalid format');

        $array = $problem->toArray();

        $this->assertArrayHasKey('field', $array);
        $this->assertSame('email', $array['field']);
        $this->assertArrayHasKey('reason', $array);
        $this->assertSame('Invalid format', $array['reason']);
    }

    public function testConvertsToJson(): void
    {
        $problem = ProblemDetails::create(404, 'Not Found')
            ->withDetail('Resource not found');

        $json = $problem->toJson();
        $decoded = json_decode($json, true);

        $this->assertIsArray($decoded);
        $this->assertSame(404, $decoded['status']);
        $this->assertSame('Not Found', $decoded['title']);
    }

    public function testConvertsToResponse(): void
    {
        $problem = ProblemDetails::create(404, 'Not Found');
        $response = new Response();

        $result = $problem->toResponse($response);

        $this->assertSame(404, $result->getStatusCode());
        $this->assertSame('application/problem+json', $result->getHeaderLine('Content-Type'));
        $this->assertNotEmpty((string) $result->getBody());
    }

    public function testCreatesFromException(): void
    {
        $exception = new \RuntimeException('Something went wrong');
        $problem = ProblemDetails::fromException($exception);

        $array = $problem->toArray();

        $this->assertSame(500, $array['status']);
        $this->assertSame('Internal Server Error', $array['title']);
        $this->assertSame(ProblemDetails::GENERIC_SERVER_ERROR_DETAIL, $array['detail']);
    }

    public function testCreatesFromExceptionIncludesServerErrorMessageWithTrace(): void
    {
        $exception = new \RuntimeException('Something went wrong');
        $problem = ProblemDetails::fromException($exception, includeTrace: true);

        $this->assertSame('Something went wrong', $problem->toArray()['detail']);
    }

    public function testCreatesFromExceptionKeepsClientErrorMessage(): void
    {
        $problem = ProblemDetails::fromException(new StatusCodeException('User 123 not found', 404));

        $array = $problem->toArray();

        $this->assertSame(404, $array['status']);
        $this->assertSame('User 123 not found', $array['detail']);
    }

    #[DataProvider('outOfRangeStatusProvider')]
    public function testCreatesFromExceptionReplacesOutOfRangeStatusWith500(int $status): void
    {
        $problem = ProblemDetails::fromException(new StatusCodeException('Odd status', $status));

        $this->assertSame(500, $problem->getStatus());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function outOfRangeStatusProvider(): iterable
    {
        yield 'success' => [200];
        yield 'below client range' => [399];
        yield 'above server range' => [600];
        yield 'zero' => [0];
    }

    /**
     * @throws \JsonException
     */
    public function testToJsonSubstitutesInvalidUtf8(): void
    {
        $problem = ProblemDetails::create(400, 'Bad Request')
            ->withDetail("Invalid \xB1\x31");

        $decoded = json_decode($problem->toJson(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($decoded);
        $this->assertSame("Invalid \u{FFFD}1", $decoded['detail']);
    }

    public function testCreatesFromExceptionWithTrace(): void
    {
        $exception = new \RuntimeException('Test error');
        $problem = ProblemDetails::fromException($exception, includeTrace: true);

        $array = $problem->toArray();

        $this->assertArrayHasKey('trace', $array);
        $this->assertArrayHasKey('file', $array);
        $this->assertArrayHasKey('line', $array);
    }

    public function testCreatesFromExceptionWithoutTrace(): void
    {
        $exception = new \RuntimeException('Test error');
        $problem = ProblemDetails::fromException($exception, includeTrace: false);

        $array = $problem->toArray();

        $this->assertArrayNotHasKey('trace', $array);
        $this->assertArrayNotHasKey('file', $array);
        $this->assertArrayNotHasKey('line', $array);
    }

    public function testGetStatusReturnsCorrectValue(): void
    {
        $problem = ProblemDetails::create(422, 'Validation Failed');

        $this->assertSame(422, $problem->getStatus());
    }

    public function testFluentInterfaceChaining(): void
    {
        $problem = ProblemDetails::create(400, 'Bad Request')
            ->withType('https://example.com/errors/validation')
            ->withDetail('Email is required')
            ->withInstance('/api/users')
            ->withAdditional('field', 'email');

        $array = $problem->toArray();

        $this->assertSame(400, $array['status']);
        $this->assertSame('Bad Request', $array['title']);
        $this->assertSame('https://example.com/errors/validation', $array['type']);
        $this->assertSame('Email is required', $array['detail']);
        $this->assertSame('/api/users', $array['instance']);
        $this->assertSame('email', $array['field']);
    }
}
