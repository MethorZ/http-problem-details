<?php

declare(strict_types=1);

namespace MethorZ\ProblemDetails\Util;

use function explode;
use function implode;
use function preg_match;
use function rtrim;
use function str_contains;
use function strcspn;
use function strlen;
use function strpbrk;
use function strpos;
use function strrpos;
use function substr;

use const PREG_OFFSET_CAPTURE;

/**
 * Removes secrets from URLs before they are logged
 *
 * Fails toward redacting more: when a part of the URL cannot be told apart from
 * a secret, it is redacted.
 *
 * - the text is split at every "scheme://"; each piece up to the next whitespace is one URL
 * - user info (user:password@) and fragment are removed
 * - every query value is replaced by REDACTED; the key of a plain key=value pair is kept
 * - entries without "=", with an empty key, or with an empty or "="-prefixed value
 *   (a padded base64 token such as abc== or abcd=) may themselves be secrets and
 *   are replaced as a whole
 * - when the authority may hold a password with a raw "/", "?", "#" or "@" (user info
 *   or a colon in the authority and an "@" later in the URL, or a non-numeric port),
 *   everything after "//" is replaced by REDACTED
 * - a URL that directly follows a query, fragment or redacted authority belongs to it
 *   and is dropped
 *
 * @internal
 */
final class UrlRedactor
{
    public const string REDACTED = 'REDACTED';

    /**
     * Start of every "scheme://"
     *
     * The scheme starts at the first letter of a run of scheme characters. The
     * lookbehind and the possessive quantifiers try every run once, so the time
     * stays linear in the text length.
     */
    private const string SCHEME_PATTERN = '~(?<![a-z0-9+.\-])[0-9+.\-]*+\K[a-z][a-z0-9+.\-]*+://~i';

    /**
     * Start of a URL with an authority: "scheme://" or scheme-less "//"
     */
    private const string AUTHORITY_PREFIX_PATTERN = '~^(?:[a-z][a-z0-9+.\-]*:)?//~i';

    /**
     * Host with an optional numeric port; anything else signals a password
     */
    private const string HOST_PORT_PATTERN = '~^(?:\[[^\]]*\]|[^:\[\]]*)(?::[0-9]*)?$~';

    /**
     * Characters at the end of a URL that usually belong to the surrounding sentence
     */
    private const string TRAILING_PUNCTUATION = '.,;:!?)]}\'"<>`';

    private const string WHITESPACE = " \t\n\r\f\v";

    /**
     * Redacts a URL (absolute, scheme-less "//host" or relative) and every URL nested in it
     */
    public static function redactUrl(string $url): string
    {
        return self::redact($url, true);
    }

    /**
     * Redacts every absolute URL (scheme://...) inside free text
     */
    public static function redactUrlsInText(string $text): string
    {
        return self::redact($text, false);
    }

    /**
     * Splits the text at every "scheme://" and redacts each piece in one pass
     */
    private static function redact(string $text, bool $startsWithUrl): string
    {
        $length = strlen($text);
        $start = $startsWithUrl ? 0 : self::nextSchemeStart($text, 0);

        // Regex failure (e.g. backtrack limit): never fall back to the unredacted text
        if ($start === false) {
            return self::REDACTED;
        }

        $result = substr($text, 0, $start);
        $dropUrl = false;

        while ($start < $length) {
            $next = self::nextSchemeStart($text, $start + 1);

            if ($next === false) {
                return self::REDACTED;
            }

            $segment = substr($text, $start, $next - $start);
            $urlLength = strcspn($segment, self::WHITESPACE);
            $hidesEnd = true;

            if (!$dropUrl) {
                [$url, $hidesEnd] = self::redactOne(substr($segment, 0, $urlLength));
                $result .= $url;
            }

            $result .= substr($segment, $urlLength);
            // The next URL continues this one: it is part of its query, fragment or password
            $dropUrl = $hidesEnd && $urlLength === strlen($segment);
            $start = $next;
        }

        return $result;
    }

    /**
     * Offset of the next "scheme://" at or after $offset, the text length if none, false on regex failure
     */
    private static function nextSchemeStart(string $text, int $offset): int|false
    {
        $found = preg_match(self::SCHEME_PATTERN, $text, $match, PREG_OFFSET_CAPTURE, $offset);

        if ($found === false) {
            return false;
        }

        return $found === 1 ? $match[0][1] : strlen($text);
    }

    /**
     * @return array{string, bool} Redacted URL, and whether its end was redacted
     */
    private static function redactOne(string $match): array
    {
        $url = rtrim($match, self::TRAILING_PUNCTUATION);
        $suffix = substr($match, strlen($url));

        if (preg_match(self::AUTHORITY_PREFIX_PATTERN, $url, $prefix) === 1) {
            $authorityStart = strlen($prefix[0]);
            $authorityLength = strcspn($url, '/?#', $authorityStart);

            if (self::hasAmbiguousAuthority($url, $authorityStart, $authorityLength)) {
                return [$prefix[0] . self::REDACTED, true];
            }

            $url = self::removeUserInfo($url, $authorityStart, $authorityLength);
        }

        // Punctuation may end a query value or fragment: drop it with them
        if (strpbrk($url, '?#') === false) {
            return [$url . $suffix, false];
        }

        return [self::redactQueryAndFragment($url), true];
    }

    /**
     * True when the authority may hold a password that does not end at the last "@" before "/", "?" or "#"
     */
    private static function hasAmbiguousAuthority(string $url, int $authorityStart, int $authorityLength): bool
    {
        $authority = substr($url, $authorityStart, $authorityLength);
        $userInfoEnd = strrpos($authority, '@');
        $hostPort = $userInfoEnd === false ? $authority : substr($authority, $userInfoEnd + 1);

        // A failed match counts as ambiguous, so a regex error redacts
        if (preg_match(self::HOST_PORT_PATTERN, $hostPort) !== 1) {
            return true;
        }

        return ($userInfoEnd !== false || str_contains($authority, ':'))
            && str_contains(substr($url, $authorityStart + $authorityLength), '@');
    }

    private static function removeUserInfo(string $url, int $authorityStart, int $authorityLength): string
    {
        $authority = substr($url, $authorityStart, $authorityLength);
        $userInfoEnd = strrpos($authority, '@');

        if ($userInfoEnd === false) {
            return $url;
        }

        return substr($url, 0, $authorityStart)
            . substr($authority, $userInfoEnd + 1)
            . substr($url, $authorityStart + $authorityLength);
    }

    private static function redactQueryAndFragment(string $url): string
    {
        $url = substr($url, 0, strcspn($url, '#'));
        $queryStart = strpos($url, '?');

        if ($queryStart === false) {
            return $url;
        }

        $query = substr($url, $queryStart + 1);
        $url = substr($url, 0, $queryStart + 1);

        if ($query === '') {
            return $url;
        }

        $redactedPairs = [];

        foreach (explode('&', $query) as $pair) {
            $redactedPairs[] = self::redactQueryPair($pair);
        }

        return $url . implode('&', $redactedPairs);
    }

    private static function redactQueryPair(string $pair): string
    {
        $separator = strpos($pair, '=');

        if ($separator === false || $separator === 0) {
            return self::REDACTED;
        }

        $value = substr($pair, $separator + 1);

        if ($value === '' || $value[0] === '=') {
            return self::REDACTED;
        }

        return substr($pair, 0, $separator) . '=' . self::REDACTED;
    }
}
