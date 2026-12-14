<?php

declare(strict_types=1);

namespace MethorZ\ProblemDetails\Tests\Unit\Util;

use MethorZ\ProblemDetails\Util\UrlRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

use function hrtime;
use function ini_set;
use function str_repeat;

final class UrlRedactorTest extends TestCase
{
    #[DataProvider('urlProvider')]
    public function testRedactsUrl(string $url, string $expected): void
    {
        $this->assertSame($expected, UrlRedactor::redactUrl($url));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function urlProvider(): iterable
    {
        yield 'no query' => ['https://api.example.com/users/1', 'https://api.example.com/users/1'];
        yield 'relative with query' => ['/test?token=abc', '/test?token=REDACTED'];
        yield 'user info' => ['https://u:p@example.com/a', 'https://example.com/a'];
        yield 'at sign in path kept' => ['https://example.com/@user', 'https://example.com/@user'];
        // A port cannot be told apart from a password cut at a raw "/"
        yield 'at sign in path after port redacted' => ['https://example.com:8443/@user', 'https://REDACTED'];
        yield 'empty port and at sign later' => ['mysql://root:/s3cret@db/app', 'mysql://REDACTED'];
        yield 'numeric port and at sign later' => ['mysql://root:12/34@db/app', 'mysql://REDACTED'];
        yield 'fragment' => ['https://example.com/a#secret', 'https://example.com/a'];
        yield 'empty query' => ['https://example.com/a?', 'https://example.com/a?'];
        yield 'mixed entries' => [
            'https://example.com/r?token=abc&flag&c2VjcmV0==&empty=&=orphan',
            'https://example.com/r?token=REDACTED&REDACTED&REDACTED&REDACTED&REDACTED',
        ];
        yield 'user info with port' => ['https://u:p@example.com:8443/a', 'https://example.com:8443/a'];
        yield 'user info with ipv6 host' => ['http://u:p@[::1]:8080/a', 'http://[::1]:8080/a'];
        yield 'password with raw at sign' => ['mysql://root:p@ss@db/app', 'mysql://db/app'];
        yield 'scheme-less user info' => ['//u:pw@example.com/x?t=1', '//example.com/x?t=REDACTED'];
        yield 'password with raw slash' => ['mysql://root:pa/ss@db/app', 'mysql://REDACTED'];
        yield 'password with raw question mark' => ['mysql://root:pa?ss@db/app', 'mysql://REDACTED'];
        yield 'password with raw hash' => ['mysql://root:pa#ss@db/app', 'mysql://REDACTED'];
        yield 'password with raw at sign and slash' => ['https://u:p@s/s@example.com/x', 'https://REDACTED'];
        yield 'user info and at sign later' => ['https://u:p@example.com/a?mail=a@b', 'https://REDACTED'];
        yield 'password without host' => ['redis://:secret', 'redis://REDACTED'];
        yield 'truncated password' => ['mysql://root:secret', 'mysql://REDACTED'];
        yield 'url with user info in path' => [
            'https://a.example/r/https://u:p@b.example/c',
            'https://a.example/r/https://b.example/c',
        ];
        yield 'url with user info in relative path' => ['/r/https://u:p@b.example/c', '/r/https://b.example/c'];
    }

    #[DataProvider('textProvider')]
    public function testRedactsUrlsInText(string $text, string $expected): void
    {
        $this->assertSame($expected, UrlRedactor::redactUrlsInText($text));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function textProvider(): iterable
    {
        yield 'no url' => ['Plain message?token=abc', 'Plain message?token=abc'];
        yield 'two urls' => [
            'GET http://a.test/x?k=1 then HTTPS://b.test/y?k=2',
            'GET http://a.test/x?k=REDACTED then HTTPS://b.test/y?k=REDACTED',
        ];
        yield 'trailing punctuation after path kept' => [
            'Failed (see https://a.test/x/y).',
            'Failed (see https://a.test/x/y).',
        ];
        yield 'trailing punctuation after query value dropped' => [
            'Failed (see https://a.test/x?code=123).',
            'Failed (see https://a.test/x?code=REDACTED',
        ];
        yield 'punctuation ending a query value dropped' => [
            'Bad https://a.test/x?p=Secret!) here',
            'Bad https://a.test/x?p=REDACTED here',
        ];
        yield 'query value of punctuation only' => [
            'Bad https://a.test/x?p=!!! here',
            'Bad https://a.test/x?REDACTED here',
        ];
        yield 'punctuation ending a fragment dropped' => [
            'Bad https://a.test/x#tok!) here',
            'Bad https://a.test/x here',
        ];
        yield 'quoted url' => [
            'Request "postgres://admin:pw@db.internal:5432/app" refused',
            'Request "postgres://db.internal:5432/app" refused',
        ];
        yield 'single-quoted url' => ["See 'https://a.test/x' now", "See 'https://a.test/x' now"];
        yield 'apostrophe in query value' => [
            "GET https://a.test/search?q=O'Brien&api_key=abc123 failed",
            'GET https://a.test/search?q=REDACTED&api_key=REDACTED failed',
        ];
        yield 'apostrophe in password' => [
            "Connect mysql://root:pa'ss@db/app failed",
            'Connect mysql://db/app failed',
        ];
        yield 'double quote in query value' => [
            'GET https://a.test/s?q=a"b&token=abc failed',
            'GET https://a.test/s?q=REDACTED&token=REDACTED failed',
        ];
        yield 'angle brackets in query value' => [
            'GET https://a.test/s?q=<b>&token=abc failed',
            'GET https://a.test/s?q=REDACTED&token=REDACTED failed',
        ];
        yield 'backtick in query value' => [
            'GET https://a.test/s?q=a`b&token=abc failed',
            'GET https://a.test/s?q=REDACTED&token=REDACTED failed',
        ];
        yield 'password with raw slash' => [
            'DSN mysql://root:pa/ss@db/app refused',
            'DSN mysql://REDACTED refused',
        ];
        yield 'password with raw hash' => [
            'DSN mysql://root:pa#ss@db/app refused',
            'DSN mysql://REDACTED refused',
        ];
        yield 'password before sentence punctuation' => [
            'Bad DSN mysql://root:secret.',
            'Bad DSN mysql://REDACTED',
        ];
        yield 'adjacent json urls' => [
            '["https://x.test/a","https://u:p@y.test/b"]',
            '["https://x.test/a","https://y.test/b"]',
        ];
        yield 'dots before scheme' => [
            'Connecting...https://u:p@x.test/a',
            'Connecting...https://x.test/a',
        ];
        yield 'digit before scheme' => ['id=1https://u:p@x.test/a', 'id=1https://x.test/a'];
        yield 'json urls without path' => [
            '["https://x.test","https://u:p@y.test"]',
            '["https://x.test","https://y.test"]',
        ];
        yield 'comma-separated urls' => [
            'amqp://primary,amqp://user:pass@backup down',
            'amqp://primary,amqp://backup down',
        ];
        yield 'url inside query value' => [
            'GET https://a.test/x?next=https://b.test/y&token=abc failed',
            'GET https://a.test/x?REDACTED failed',
        ];
    }

    public function testManyChainedSchemesAreLinear(): void
    {
        $text = str_repeat('a://', 20000);

        $start = hrtime(true);
        $redacted = UrlRedactor::redactUrlsInText($text);
        $seconds = (hrtime(true) - $start) / 1e9;

        $this->assertSame($text, $redacted);
        $this->assertLessThan(1.0, $seconds);
    }

    /**
     * Without PCRE JIT the previous pattern needed quadratic time for a long letter run
     */
    #[RunInSeparateProcess]
    public function testLongLetterRunIsLinearWithoutJit(): void
    {
        ini_set('pcre.jit', '0');
        $text = str_repeat('a', 200000) . ' https://u:p@x.test/?t=1';

        $start = hrtime(true);
        $redacted = UrlRedactor::redactUrlsInText($text);
        $seconds = (hrtime(true) - $start) / 1e9;

        $this->assertSame(str_repeat('a', 200000) . ' https://x.test/?t=REDACTED', $redacted);
        $this->assertLessThan(1.0, $seconds);
    }

    #[RunInSeparateProcess]
    public function testRegexFailureReturnsPlaceholder(): void
    {
        ini_set('pcre.jit', '0');
        $previousLimit = ini_set('pcre.backtrack_limit', '1');

        try {
            $redacted = UrlRedactor::redactUrlsInText('See https://u:p@x.test/?t=1');
        } finally {
            ini_set('pcre.backtrack_limit', (string) $previousLimit);
        }

        $this->assertSame(UrlRedactor::REDACTED, $redacted);
    }
}
