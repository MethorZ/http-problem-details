# MethorZ Error Handler Middleware

**Comprehensive error handling middleware for PSR-15 applications with RFC 9457 Problem Details support**

[![CI](https://github.com/MethorZ/http-problem-details/actions/workflows/ci.yml/badge.svg)](https://github.com/MethorZ/http-problem-details/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/MethorZ/http-problem-details/graph/badge.svg)](https://codecov.io/gh/MethorZ/http-problem-details)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%209-brightgreen.svg)](https://phpstan.org/)
[![PHP Version](https://img.shields.io/badge/php-~8.4.28%20%7C%7C%20~8.5.13%20%7C%7C%20~8.6.0-blue)](https://php.net)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)

Production-ready error handling with RFC 9457 Problem Details, environment-aware formatting, automatic logging, and developer-friendly stack traces. Zero configuration, works out-of-the-box.

---

## ✨ Features

- 📋 **RFC 9457 Compliance** - Standardized error responses (Problem Details)
- 🔍 **Environment-Aware** - Stack traces in dev, sanitized messages in production
- 📝 **Automatic Logging** - PSR-3 logger integration with context
- 🎯 **Custom Exception Mapping** - Map exceptions to HTTP status codes
- 🔗 **Exception Chaining** - Captures and formats previous exception details
- 💡 **Developer-Friendly** - Detailed debugging info in development mode
- 🌍 **Production-Safe** - No sensitive data leaks in production
- 🎨 **Framework Agnostic** - Works with any PSR-15 application

---

## 📦 Installation

```bash
composer require methorz/http-problem-details
```

---

## 🚀 Quick Start

### **Basic Usage**

```php
use MethorZ\ProblemDetails\Middleware\ErrorHandlerMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;

$middleware = new ErrorHandlerMiddleware(
    new Psr17Factory()
);

// Add to middleware pipeline (first!)
$app->pipe($middleware);
```

**Production Response** (500 Internal Server Error):
```json
{
  "type": "about:blank",
  "title": "Internal Server Error",
  "status": 500,
  "detail": "An error occurred"
}
```

**Development Response** (with stack trace):
```json
{
  "type": "about:blank",
  "title": "Internal Server Error",
  "status": 500,
  "detail": "Division by zero",
  "trace": "#0 /path/to/file.php(42): calculate()...",
  "file": "/path/to/file.php",
  "line": 42,
  "request_method": "POST",
  "request_uri": "https://api.example.com/calculate",
  "exception_class": "DivisionByZeroError"
}
```

---

## 📖 Detailed Usage

### **With Logger Integration**

```php
use MethorZ\ProblemDetails\Middleware\ErrorHandlerMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use Monolog\Logger;

$logger = new Logger('app');

$middleware = new ErrorHandlerMiddleware(
    new Psr17Factory(),
    $logger // PSR-3 logger
);
```

**Logged Context**:
```
[2024-11-26 10:30:00] app.ERROR: Exception caught: User not found {
    "exception_class": "App\\Exception\\NotFoundException",
    "exception_message": "User not found",
    "exception_code": 0,
    "exception_file": "/app/src/Service/UserService.php",
    "exception_line": 42,
    "request_method": "GET",
    "request_uri": "https://api.example.com/users/123"
}
```

The logged `request_uri` (absolute, scheme-less `//host/...` or relative `/path?query`) never contains credentials, fragments or query values: user info and fragment are removed and every query value is replaced by `REDACTED`. Keys of `key=value` pairs are kept; bare entries, empty keys and empty or `=`-padded values (`abc==`) are replaced whole, e.g. `/reset?token=REDACTED&page=REDACTED`. When the authority may hold a password with a raw `/`, `?`, `#` or `@` (user info or a colon in the authority and another `@` later in the URL, or a non-numeric port), everything after `//` is replaced: `mysql://root:pa/ss@db/app` and `mysql://root:12/34@db/app` log as `mysql://REDACTED`, and so does a harmless `https://host:8443/@user`. The text is split at every `scheme://`, so nested and adjacent URLs (`amqp://a,amqp://user:pw@b`, `/r/https://user:pw@b/`) are redacted each on their own; a URL that directly follows a query or fragment (`?next=https://...`) belongs to it and is dropped.

Inside the exception message (log message and `exception_message`), only absolute URLs with a scheme (`scheme://...`) are redacted, with the same rules. The redactor errs toward removing too much; known limits:

- Relative (`/reset?token=abc`) and scheme-less (`//user:pw@host/`) URLs inside the message are logged unchanged.
- URLs with JSON-escaped slashes (`https:\/\/user:pw@host`, the `json_encode` default) are not redacted; encode with `JSON_UNESCAPED_SLASHES` if the message is logged.
- A URL in the message ends at the first whitespace. A raw space in a query value or password cuts the URL short and the text after it is logged unchanged: `https://a.test/s?q=a b&token=abc` logs as `https://a.test/s?q=REDACTED b&token=abc`, and `mysql://root:pa ss@db/app` as `mysql://REDACTED ss@db/app`. If the part before the space is all digits it looks like a port and is kept: `mysql://root:1234 5@db/app` is logged unchanged.
- A user name without password that contains a raw `/`, `?` or `#` is read as host and path: `https://to/ken@host/x` is logged unchanged.
- Path segments are never redacted (`https://a.test/reset/abc123` is logged unchanged).
- Quotes, apostrophes, angle brackets and backticks belong to the URL; at its end they count as punctuation. Punctuation after a query or fragment is dropped with it, so `{"url":"https://a.test/x?t=1","user":"bob"}` logs as `{"url":"https://a.test/x?t=REDACTED`.

A logger that throws (unreachable backend, full disk) never replaces the error being handled: the client still gets the Problem Details response for the original exception. The logger failure is reported through PHP's `error_log()` with the class names of both throwables only, because the message of a logger failure may contain connection details.

### **Development vs Production Mode**

```php
// Development: Include stack traces and debug info
$devMiddleware = new ErrorHandlerMiddleware(
    $responseFactory,
    $logger,
    isDevelopment: true // ← Enable debug mode
);

// Production: Sanitized error messages
$prodMiddleware = new ErrorHandlerMiddleware(
    $responseFactory,
    $logger,
    isDevelopment: false // ← Production safe
);
```

### **Custom Exception Status Mapping**

```php
use App\Exception\NotFoundException;
use App\Exception\ValidationException;

$middleware = new ErrorHandlerMiddleware(
    $responseFactory,
    $logger,
    exceptionStatusMap: [
        NotFoundException::class => 404,
        ValidationException::class => 422,
        \InvalidArgumentException::class => 400,
    ]
);
```

**Before**:
- `NotFoundException` → 500 Internal Server Error ❌

**After**:
- `NotFoundException` → 404 Not Found ✅
- `ValidationException` → 422 Unprocessable Entity ✅

---

## 🎯 RFC 9457 Problem Details

### **Building Custom Problem Details**

```php
use MethorZ\ProblemDetails\Response\ProblemDetails;
use Nyholm\Psr7\Response;

$problem = ProblemDetails::create(404, 'Not Found')
    ->withType('https://api.example.com/problems/user-not-found')
    ->withDetail('User with ID 123 does not exist')
    ->withInstance('/api/users/123')
    ->withAdditional('user_id', 123);

$response = $problem->toResponse(new Response());
```

**Response**:
```json
{
  "type": "https://api.example.com/problems/user-not-found",
  "title": "Not Found",
  "status": 404,
  "detail": "User with ID 123 does not exist",
  "instance": "/api/users/123",
  "user_id": 123
}
```

### **Creating from Exception**

```php
$exception = new NotFoundException('User not found');

// Production mode
$problem = ProblemDetails::fromException($exception, includeTrace: false);

// Development mode
$problem = ProblemDetails::fromException($exception, includeTrace: true);
```

For 5xx statuses, `fromException()` without `includeTrace: true` sets `detail` to `"An error occurred"` (`ProblemDetails::GENERIC_SERVER_ERROR_DETAIL`) instead of the exception message. 4xx messages are kept.

---

## 🔍 Environment-Aware Behavior

### **Development Mode** (`isDevelopment: true`)

**Response includes**:
- ✅ Full exception message
- ✅ Stack trace
- ✅ File path and line number
- ✅ Exception class name
- ✅ Request method and URI
- ✅ Previous exception chain

**Use when**: Local development, staging, testing

### **Production Mode** (`isDevelopment: false`)

**Response includes**:
- ✅ HTTP status code
- ✅ Generic title
- ✅ Exception message for 4xx responses (make sure it is safe to show)
- ✅ Generic `"An error occurred"` detail for 5xx responses (the exception message is only logged)
- ❌ NO stack traces
- ❌ NO file paths
- ❌ NO internal details

**Use when**: Production, public APIs

---

## 📊 HTTP Status Code Mapping

| Exception Type | Status Code | Log Level |
|----------------|-------------|-----------|
| Client errors (4xx) | 400-499 | `warning` |
| Server errors (5xx) | 500-599 | `error` |

A status from `getStatusCode()` or `exceptionStatusMap` outside 400-599 or not an `int` (for example 200, 302, 0, 600 or `"404"`) is replaced by 500. A `getStatusCode()` that is not public, or that throws, is ignored (500).

**Supported Status Codes**:
```
400 Bad Request
401 Unauthorized
403 Forbidden
404 Not Found
405 Method Not Allowed
408 Request Timeout
409 Conflict
422 Unprocessable Entity
429 Too Many Requests
500 Internal Server Error
501 Not Implemented
502 Bad Gateway
503 Service Unavailable
504 Gateway Timeout
```

---

## 🔗 Exception Chaining

Automatically captures and formats exception chains:

```php
try {
    $db->connect(); // Throws PDOException
} catch (PDOException $e) {
    throw new DatabaseException('Failed to connect', 0, $e); // Wraps PDOException
}
```

**Development Response** (with `previous_exception`):
```json
{
  "status": 500,
  "title": "Internal Server Error",
  "detail": "Failed to connect",
  "trace": "...",
  "previous_exception": {
    "class": "PDOException",
    "message": "SQLSTATE[HY000] [2002] Connection refused",
    "file": "/app/src/Database.php",
    "line": 25
  }
}
```

---

## 🧪 Testing

```bash
# Run tests
composer test

# Static analysis
composer analyze

# Code style
composer cs-check
composer cs-fix
```

**Test Coverage**: 109 tests, 212 assertions, 100% passing

---

## 🛠️ Use Cases

### **1. REST API Error Handling**

```php
// Global error handler (first middleware)
$app->pipe(new ErrorHandlerMiddleware(
    $responseFactory,
    $logger,
    isDevelopment: $_ENV['APP_ENV'] === 'development'
));

// All uncaught exceptions become RFC 9457 responses
```

### **2. Custom Application Exceptions**

```php
namespace App\Exception;

class UserNotFoundException extends \RuntimeException
{
    public function getStatusCode(): int
    {
        return 404; // ← Automatically used by middleware
    }
}
```

### **3. Validation Error Responses**

```php
$middleware = new ErrorHandlerMiddleware(
    $responseFactory,
    $logger,
    exceptionStatusMap: [
        ValidationException::class => 422,
    ]
);

throw new ValidationException('Email is required');
// → 422 Unprocessable Entity with Problem Details
```

### **4. Microservices Error Consistency**

All services return the same RFC 9457 format:
```json
{
  "type": "about:blank",
  "title": "Not Found",
  "status": 404,
  "detail": "Resource not found"
}
```

---

## 🔧 Configuration Examples

### **Mezzio / Laminas**

```php
// config/autoload/middleware.global.php
use MethorZ\ProblemDetails\Middleware\ErrorHandlerMiddleware;

return [
    'dependencies' => [
        'factories' => [
            ErrorHandlerMiddleware::class => function ($container): ErrorHandlerMiddleware {
                return new ErrorHandlerMiddleware(
                    $container->get(ResponseFactoryInterface::class),
                    $container->get(LoggerInterface::class),
                    isDevelopment: $_ENV['APP_ENV'] === 'development',
                    exceptionStatusMap: [
                        NotFoundException::class => 404,
                        ValidationException::class => 422,
                    ],
                );
            },
        ],
    ],
];

// config/pipeline.php
$app->pipe(ErrorHandlerMiddleware::class); // FIRST middleware!
```

### **Slim Framework**

```php
use MethorZ\ProblemDetails\Middleware\ErrorHandlerMiddleware;

$app->add(new ErrorHandlerMiddleware(
    $responseFactory,
    $logger,
    isDevelopment: $_ENV['DEBUG'] === 'true'
));
```

---

## 📚 Resources

- [RFC 9457: Problem Details for HTTP APIs](https://www.rfc-editor.org/rfc/rfc9457) (obsoletes RFC 9457)
- [PSR-3: Logger Interface](https://www.php-fig.org/psr/psr-3/)
- [PSR-15: HTTP Server Middleware](https://www.php-fig.org/psr/psr-15/)

---

## 🔗 Related Packages

This package is part of the MethorZ HTTP middleware ecosystem:

| Package | Description |
|---------|-------------|
| **[methorz/http-dto](https://github.com/methorz/http-dto)** | Automatic HTTP ↔ DTO conversion with validation |
| **[methorz/http-problem-details](https://github.com/methorz/http-problem-details)** | RFC 9457 error handling (this package) |
| **[methorz/http-cache-middleware](https://github.com/methorz/http-cache-middleware)** | HTTP caching with ETag support |
| **[methorz/http-request-logger](https://github.com/methorz/http-request-logger)** | Structured logging with request tracking |
| **[methorz/openapi-generator](https://github.com/methorz/openapi-generator)** | Automatic OpenAPI spec generation |

These packages work together seamlessly in PSR-15 applications.

---

## 💡 Best Practices

### **DO**
- ✅ Place error middleware FIRST in pipeline
- ✅ Use `isDevelopment` based on environment variable
- ✅ Map domain exceptions to appropriate HTTP status codes
- ✅ Log exceptions with context for debugging
- ✅ Use PSR-3 logger for centralized log management

### **DON'T**
- ❌ Don't expose stack traces in production (`isDevelopment: false`)
- ❌ Don't return 500 for client errors (use 4xx instead)
- ❌ Don't log sensitive data (passwords, tokens) in error context
- ❌ Don't catch errors before error middleware (let it handle them)

---

## 🔒 Security Considerations

### **Sensitive Data**
- ✅ Production mode hides file paths and stack traces
- ✅ Production mode replaces 5xx exception messages with a generic detail
- ✅ 4xx exception messages are still included (ensure they're safe!)
- ✅ Logged request URIs have user info removed and query values redacted
- ✅ Mezzio `ConfigProvider` enables development mode only for `'debug' => true` (boolean); strings such as `"false"` or `"true"` keep production mode
- ✅ Logger context can be filtered/redacted
- ❌ Don't include passwords, tokens, or PII in exception messages

### **Information Disclosure**
```php
// ❌ BAD: Leaks sensitive info
throw new Exception("DB connection failed: password='secret123'");

// ✅ GOOD: Generic message
throw new DatabaseException("Failed to connect to database");
```

---

## 📄 License

MIT License. See [LICENSE](LICENSE) for details.

---

## 🤝 Contributing

Contributions welcome! See [CONTRIBUTING.md](CONTRIBUTING.md) for guidelines.

---

## 🔗 Links

- [Changelog](CHANGELOG.md)
- [Contributing](CONTRIBUTING.md)
- [Security](SECURITY.md)
- [Issues](https://github.com/MethorZ/http-problem-details/issues)

