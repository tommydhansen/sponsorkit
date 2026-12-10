<?php

declare(strict_types=1);

namespace Sponsorkit\Internal;

use Sponsorkit\SponsorkitError;

/**
 * Small helpers shared by the client and the server helper.
 *
 * @internal
 */
final class Util
{
    /** Default `apiBaseUrl`: the Sponsorkit API origin (PROTOCOL §7). */
    public const DEFAULT_API_BASE_URL = 'https://api.sponsorkit.io';
    /** Default `siteBaseUrl`: the Sponsorkit site (sign-in and checkout pages, PROTOCOL §7). */
    public const DEFAULT_SITE_BASE_URL = 'https://ffmathy.github.io/sponsorkit';
    /** Default per-request timeout in seconds (PROTOCOL §7.0). */
    public const DEFAULT_REQUEST_TIMEOUT = 30.0;
    /** Upper bound for an honoured `Retry-After` (24 h). */
    public const MAX_RETRY_AFTER = 86400.0;
    /** `Retry-After` assumed for a 429 without a usable header. */
    public const DEFAULT_RETRY_AFTER = 60.0;

    private function __construct()
    {
    }

    /** Whether an environment variable is *set*: non-empty and not `0`/`false` (case-insensitive). */
    public static function flag(?string $value): bool
    {
        if ($value === null) {
            return false;
        }
        $v = strtolower(trim($value));
        return $v !== '' && $v !== '0' && $v !== 'false';
    }

    /** `sks_` followed by printable ASCII (header-safe). */
    public static function isSessionToken(mixed $value): bool
    {
        return is_string($value) && preg_match('/^sks_[\x21-\x7e]+$/D', $value) === 1;
    }

    /** A monotonic clock in seconds, for deadlines. */
    public static function monotonic(): float
    {
        return hrtime(true) / 1e9;
    }

    /**
     * Validate a duration: a finite number of seconds `> 0` (`>= 0` with `$allowZero`).
     *
     * @throws SponsorkitError invalid_config
     */
    public static function seconds(mixed $value, string $name, bool $allowZero = false): float
    {
        if (!is_int($value) && !is_float($value)) {
            throw new SponsorkitError(SponsorkitError::INVALID_CONFIG, "{$name} must be a number of seconds");
        }
        $v = (float) $value;
        if (!is_finite($v) || $v < 0 || ($v == 0 && !$allowZero)) {
            $kind = $allowZero ? 'non-negative' : 'positive';
            throw new SponsorkitError(SponsorkitError::INVALID_CONFIG, "{$name} must be a finite {$kind} number of seconds");
        }
        return $v;
    }

    /** ISO-8601 UTC with milliseconds and a `Z` suffix. */
    public static function iso(\DateTimeInterface $dt): string
    {
        return \DateTimeImmutable::createFromInterface($dt)
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s.v\Z');
    }

    /** Seconds since the epoch, with microseconds. */
    public static function timestamp(\DateTimeInterface $dt): float
    {
        return (float) $dt->format('U.u');
    }

    /**
     * Parse an ISO-8601 date-time (`Z` or an offset; naive values are UTC). Fractional seconds of any
     * length are accepted (PROTOCOL §7.0). Returns null when the value is not a valid date-time.
     */
    public static function parseIso(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value)) {
            return null;
        }
        $m = [];
        if (preg_match(
            '/^(\d{4}-\d{2}-\d{2})[Tt ](\d{2}:\d{2}:\d{2})(?:[.,](\d+))?(Z|z|[+-]\d{2}:?\d{2})?$/D',
            trim($value),
            $m,
        ) !== 1) {
            return null;
        }
        $fraction = substr(($m[3] ?? '') . '000000', 0, 6);
        $zone = $m[4] ?? '';
        if ($zone === '' || $zone === 'Z' || $zone === 'z') {
            $zone = '+00:00';
        } elseif (strlen($zone) === 5) {
            $zone = substr($zone, 0, 3) . ':' . substr($zone, 3);
        }
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.uP', "{$m[1]}T{$m[2]}.{$fraction}{$zone}");
        $errors = \DateTimeImmutable::getLastErrors();
        if ($dt === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }
        return $dt;
    }

    /**
     * `<base><path>?<urlencoded params>`.
     *
     * @param array<string, string> $params
     */
    public static function buildUrl(string $base, string $path, array $params): string
    {
        if ($params === []) {
            return $base . $path;
        }
        return $base . $path . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Validate a base URL (an origin, optionally with a path prefix) and normalize it: scheme and
     * host lowercased, default port dropped, trailing slashes trimmed. A query, fragment or userinfo
     * is invalid (PROTOCOL §7: an origin plus an optional path).
     *
     * @throws SponsorkitError invalid_config
     */
    public static function normalizeBaseUrl(mixed $url, string $name = 'apiBaseUrl'): string
    {
        if (!is_string($url)) {
            throw new SponsorkitError(SponsorkitError::INVALID_CONFIG, "{$name} must be a string");
        }
        $raw = trim($url);
        $parts = preg_match('/[\x00-\x20\x7f]/', $raw) === 1 ? false : parse_url($raw);
        if ($parts === false) {
            throw new SponsorkitError(SponsorkitError::INVALID_CONFIG, "Invalid {$name} \"{$url}\"");
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        if (($scheme !== 'http' && $scheme !== 'https') || $host === '') {
            throw new SponsorkitError(SponsorkitError::INVALID_CONFIG, "{$name} must be an http(s) URL, got \"{$url}\"");
        }
        if (
            isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])
            || str_contains($raw, '?') || str_contains($raw, '#')
        ) {
            throw new SponsorkitError(
                SponsorkitError::INVALID_CONFIG,
                "{$name} must be an origin plus an optional path, got \"{$url}\"",
            );
        }
        if (str_contains($host, ':') && !str_starts_with($host, '[')) {
            $host = "[{$host}]";
        }
        $port = $parts['port'] ?? null;
        if ($port !== null && $port !== ($scheme === 'https' ? 443 : 80)) {
            $host .= ":{$port}";
        }
        return "{$scheme}://{$host}" . rtrim($parts['path'] ?? '', '/');
    }

    /**
     * `[api, site]` after the PROTOCOL §7 defaulting rule. Null and "" count as unset. An unset site
     * base URL is the API base URL when that was set, else the default site.
     *
     * @return array{0: string, 1: string}
     */
    public static function resolveBaseUrls(?string $apiBaseUrl, ?string $siteBaseUrl): array
    {
        $api = ($apiBaseUrl !== null && $apiBaseUrl !== '') ? self::normalizeBaseUrl($apiBaseUrl, 'apiBaseUrl') : null;
        $site = ($siteBaseUrl !== null && $siteBaseUrl !== '') ? self::normalizeBaseUrl($siteBaseUrl, 'siteBaseUrl') : null;
        return [$api ?? self::DEFAULT_API_BASE_URL, $site ?? $api ?? self::DEFAULT_SITE_BASE_URL];
    }

    /** The `code` of an `application/problem+json` body, if any. */
    public static function problemCode(mixed $body): ?string
    {
        return is_array($body) && isset($body['code']) && is_string($body['code']) ? $body['code'] : null;
    }

    /**
     * Parse `Retry-After` (delta seconds or an HTTP date). Null when absent or invalid; non-finite
     * values are invalid; finite ones are clamped to `[0, MAX_RETRY_AFTER]`.
     */
    public static function parseRetryAfter(?string $value, float $now): ?float
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $value = trim($value);
        if (is_numeric($value)) {
            $seconds = (float) $value;
        } else {
            $when = \DateTimeImmutable::createFromFormat(\DateTimeInterface::RFC7231, $value, new \DateTimeZone('UTC'));
            if ($when === false) {
                $ts = strtotime($value);
                if ($ts === false) {
                    return null;
                }
                $seconds = $ts - $now;
            } else {
                $seconds = self::timestamp($when) - $now;
            }
        }
        if (!is_finite($seconds)) {
            return null;
        }
        return min(self::MAX_RETRY_AFTER, max(0.0, $seconds));
    }

    /** Compact JSON with unescaped slashes and Unicode. */
    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** Decode JSON into PHP arrays; null when it is not valid JSON. */
    public static function decode(string $text): mixed
    {
        try {
            return json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }

    /** Whether a decoded JSON value is an object (a string-keyed array; `{}` decodes to `[]`). */
    public static function isObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || !array_is_list($value));
    }

    /** Write to stderr (works outside the CLI SAPI too). */
    public static function stderr(string $text): void
    {
        $stream = defined('STDERR') ? STDERR : @fopen('php://stderr', 'wb');
        if (is_resource($stream)) {
            @fwrite($stream, $text);
        }
    }
}
