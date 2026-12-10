<?php

declare(strict_types=1);

namespace Sponsorkit\Internal;

/**
 * Strict readers for decoded JSON. They throw {@see \UnexpectedValueException} on anything
 * malformed; callers turn that into "absent" or a `network_error`.
 *
 * @internal
 */
final class Read
{
    private function __construct()
    {
    }

    /** @return array<string, mixed> */
    public static function obj(mixed $value, string $what): array
    {
        if (!Util::isObject($value)) {
            throw new \UnexpectedValueException("{$what} must be an object");
        }
        /** @var array<string, mixed> $value */
        return $value;
    }

    /** @param array<string, mixed> $d */
    public static function str(array $d, string $key): string
    {
        if (!array_key_exists($key, $d) || !is_string($d[$key])) {
            throw new \UnexpectedValueException("{$key} must be a string");
        }
        return $d[$key];
    }

    /** @param array<string, mixed> $d */
    public static function optStr(array $d, string $key): ?string
    {
        $v = $d[$key] ?? null;
        if ($v !== null && !is_string($v)) {
            throw new \UnexpectedValueException("{$key} must be a string or null");
        }
        return $v;
    }

    /** @param array<string, mixed> $d */
    public static function bool(array $d, string $key): bool
    {
        if (!array_key_exists($key, $d) || !is_bool($d[$key])) {
            throw new \UnexpectedValueException("{$key} must be a boolean");
        }
        return $d[$key];
    }

    /**
     * @param array<string, mixed> $d
     * @param list<string> $allowed
     */
    public static function enum(array $d, string $key, array $allowed): string
    {
        $v = self::str($d, $key);
        if (!in_array($v, $allowed, true)) {
            throw new \UnexpectedValueException("{$key} must be one of " . implode(', ', $allowed) . ", got \"{$v}\"");
        }
        return $v;
    }

    /** @return list<mixed> */
    public static function list(mixed $value, string $what): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new \UnexpectedValueException("{$what} must be a list");
        }
        return $value;
    }
}
