# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.3.1] - 2026-12-15

### Changed

- Copyright holder in LICENSE is now MethorZ.

## [1.3.0] - 2026-12-15

### Fixed
- A logger that throws no longer masks the original error: `ErrorHandlerMiddleware` catches the failure, reports it through `error_log()` (class names only) and still returns the Problem Details response for the original exception. Previously the logger exception escaped from the error handler.
- Docblock of `ProblemDetails` named the non-existent `HttpProblem::create()`.

### Changed
- `psr/http-factory` floor raised from `^1.0` to `^1.1`: 1.0.2 triggers three PHP 8.4 deprecations (implicitly nullable parameters in `UploadedFileFactoryInterface`) when dependencies are resolved to their lowest versions.
- Documentation refers to RFC 9457, which obsoletes RFC 7807 (the `application/problem+json` format is unchanged); the `rfc-9457` keyword was added.
- Internal: `assert()` replaced by an explicit logger parameter in `logException()`.
- PHPStan: the baseline (33 test-only entries) and the wildcard ignore are gone; the checked-exception rule is ignored for `tests/` only (with justification in `phpstan.neon`), and the copy-pasted Symfony Validator setting is removed. CI runs the tests against lowest and highest dependencies and keys the Composer cache on `composer.json`. PHPUnit fails on deprecations, notices, warnings and risky tests (schema 13.5).

## [1.2.0] - 2026-12-14

### Security
- Production responses no longer expose 5xx exception messages: `ErrorHandlerMiddleware` (with `isDevelopment: false`) and `ProblemDetails::fromException()` (without `includeTrace: true`) send `"detail": "An error occurred"` (`ProblemDetails::GENERIC_SERVER_ERROR_DETAIL`). 4xx messages are unchanged. **Behaviour change:** clients that read 5xx `detail` now get the generic text; the message is still logged.
- Mezzio `ConfigProvider` enables development mode (stack traces, file paths) only when `debug` is boolean `true`. Previously any truthy value, including the string `"false"`, enabled it. **Behaviour change:** `"true"`, `1` and similar values now keep production mode.
- Absolute `scheme://` URLs inside logged exception messages (log message and `exception_message` context) are redacted with the same rules as `request_uri`. A URL ends at the first whitespace; quotes, apostrophes, angle brackets and backticks are part of it, and punctuation after a query or fragment is dropped. Relative and scheme-less (`//host`) URLs inside messages are not redacted, nor is text after a raw space in a URL (see README, "Logged Context").
- Logged `request_uri` (absolute, scheme-less `//host` or relative) no longer contains query-string values, URI user info or the fragment: values are replaced by `REDACTED`, keys of `key=value` pairs are kept; bare entries, empty keys and empty or `=`-padded values (`abc==`) are replaced whole. If the authority may hold a password with a raw `/`, `?`, `#` or `@` (user info or a colon in the authority and a later `@`, or a non-numeric port), everything after `//` is replaced by `REDACTED`. Text is split at every `scheme://`, so nested and adjacent URLs are redacted each on their own; a URL directly after a query or fragment is dropped with it.

### Fixed
- An exception message with invalid UTF-8 no longer makes the error handler throw `JsonException`; invalid bytes are replaced by U+FFFD.
- A status from `getStatusCode()` or from `exceptionStatusMap` / `problem_details.exception_map` that is outside 400-599 or not an `int` (for example 200, 302, 0, 600 or `"404"`) is replaced by 500, in the middleware and in `ProblemDetails::fromException()`. Previously such values produced a non-error response, a `TypeError` or an `InvalidArgumentException` from the response factory. **Behaviour change** for exceptions or map entries that used non-error statuses.
- A non-public or throwing `getStatusCode()` no longer makes the error handler throw; the status falls back to 500.

### Changed
- PHP requirement raised to `~8.4.28 || ~8.5.13 || ~8.6.0` (8.4.28 and 8.5.13 are security releases). PHP 8.6 is now supported.
- Updated development dependencies: phpunit/phpunit ^13.5, phpstan/phpstan ^2.4, slevomat/coding-standard ^8.32, squizlabs/php_codesniffer ^4.0.4, nyholm/psr7 ^1.8.2 (older releases emit PHP 8.4 deprecations).

## [1.1.0] - 2026-10-22

### Changed
- PHP requirement raised to `~8.4.27 || ~8.5.12` (releases patched for php2shell: CVE-2026-109618, CVE-2026-109619). PHP 8.2 and 8.3 are no longer supported.
- Updated development dependencies: phpunit/phpunit ^13.4, phpstan/phpstan ^2.3, slevomat/coding-standard ^8.31, squizlabs/php_codesniffer ^4.0.1.

## [1.0.0] - 2025-11-27

### Added
- Initial release of HTTP Problem Details middleware
- PSR-15 error handling middleware
- RFC 7807 Problem Details support
- Automatic exception to Problem Details conversion
- PSR-3 logging integration
- Customizable error response format
- Development vs production mode
- Stack trace inclusion (development mode)
- JSON problem details responses
- HTTP status code mapping
- Framework-agnostic implementation
- Comprehensive test suite
- Complete documentation with examples

[Unreleased]: https://github.com/methorz/http-problem-details/compare/v1.3.1...HEAD
[1.3.1]: https://github.com/methorz/http-problem-details/compare/v1.3.0...v1.3.1
[1.3.0]: https://github.com/methorz/http-problem-details/releases/tag/v1.3.0
[1.2.0]: https://github.com/methorz/http-problem-details/releases/tag/v1.2.0
[1.1.0]: https://github.com/methorz/http-problem-details/releases/tag/v1.1.0
[1.0.0]: https://github.com/methorz/http-problem-details/releases/tag/v1.0.0
