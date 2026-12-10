<?php

declare(strict_types=1);

namespace Sponsorkit\Tests\Conformance;

/**
 * Port of sdks/conformance/src/matcher.ts (README "Matchers" and "Request expectations").
 *
 * Values are JSON decoded as objects ({@see \stdClass}) so that `{}` and `[]` stay distinct.
 */
final class Matcher
{
    private const ISO_DATETIME = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/';

    private static ?\stdClass $missing = null;

    /** The "absent" sentinel. */
    public static function missing(): \stdClass
    {
        return self::$missing ??= new \stdClass();
    }

    /**
     * Replace `$NAME` variables in every string; longest names first.
     *
     * @param array<string, string> $vars
     */
    public static function substitute(mixed $value, array $vars): mixed
    {
        $names = array_keys($vars);
        usort($names, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $walk = static function (mixed $v) use (&$walk, $names, $vars): mixed {
            if (is_string($v)) {
                foreach ($names as $n) {
                    $v = str_replace($n, $vars[$n], $v);
                }
                return $v;
            }
            if (is_array($v)) {
                return array_map($walk, $v);
            }
            if ($v instanceof \stdClass && $v !== self::missing()) {
                $out = new \stdClass();
                foreach (get_object_vars($v) as $k => $x) {
                    $out->{$k} = $walk($x);
                }
                return $out;
            }
            return $v;
        };
        return $walk($value);
    }

    /** @return list<string> Mismatch descriptions; empty means it matches. */
    public static function match(mixed $actual, mixed $expected, string $path = '$'): array
    {
        if (self::isOperator($expected)) {
            $errors = [];
            foreach (get_object_vars($expected) as $op => $arg) {
                switch ($op) {
                    case '$exact':
                        if ($actual === self::missing() || !self::deepEqual($actual, $arg)) {
                            $errors[] = "{$path}: expected exactly " . self::js($arg) . ', got ' . self::js($actual);
                        }
                        break;
                    case '$regex':
                        if (!is_string($actual) || preg_match('/' . str_replace('/', '\/', (string) $arg) . '/u', $actual) !== 1) {
                            $errors[] = "{$path}: " . self::js($actual) . " does not match /{$arg}/";
                        }
                        break;
                    case '$absent':
                        if ($arg === true && $actual !== self::missing() && $actual !== null) {
                            $errors[] = "{$path}: expected absent or null, got " . self::js($actual);
                        }
                        break;
                    case '$any':
                        if ($arg === true && $actual === self::missing()) {
                            $errors[] = "{$path}: expected a value";
                        }
                        break;
                    case '$type':
                        $ok = match ($arg) {
                            'datetime' => is_string($actual) && preg_match(self::ISO_DATETIME, $actual) === 1,
                            'integer' => is_int($actual) || (is_float($actual) && floor($actual) === $actual),
                            default => $actual !== self::missing() && self::typeOf($actual) === $arg,
                        };
                        if (!$ok) {
                            $errors[] = "{$path}: expected type {$arg}, got " . self::js($actual);
                        }
                        break;
                    case '$len':
                        $n = is_array($actual) ? count($actual) : (is_string($actual) ? mb_strlen($actual) : null);
                        if ($n !== $arg) {
                            $errors[] = "{$path}: expected length {$arg}, got " . var_export($n, true);
                        }
                        break;
                    case '$oneOf':
                        $any = false;
                        foreach ($arg as $option) {
                            if (self::match($actual, $option, $path) === []) {
                                $any = true;
                                break;
                            }
                        }
                        if (!$any) {
                            $errors[] = "{$path}: " . self::js($actual) . ' matches none of ' . self::js($arg);
                        }
                        break;
                    case '$url':
                        if (!is_string($actual)) {
                            $errors[] = "{$path}: " . self::js($actual) . ' is not a URL';
                            break;
                        }
                        $u = parse_url($actual);
                        $base = ($u['scheme'] ?? '') . '://' . ($u['host'] ?? '') . (isset($u['port']) ? ':' . $u['port'] : '') . ($u['path'] ?? '/');
                        if ($base !== $arg->base) {
                            $errors[] = "{$path}: URL base {$base} !== {$arg->base}";
                        }
                        if (isset($arg->query)) {
                            $errors = [...$errors, ...self::match(self::parseQuery($u['query'] ?? ''), $arg->query, "{$path}?")];
                        }
                        break;
                    case '$keys':
                        $keys = $actual instanceof \stdClass && $actual !== self::missing() ? array_keys(get_object_vars($actual)) : [];
                        $want = $arg;
                        sort($keys);
                        sort($want);
                        if ($keys !== $want) {
                            $errors[] = "{$path}: keys " . self::js($keys) . ' !== ' . self::js($want);
                        }
                        break;
                    default:
                        $errors[] = "{$path}: unknown operator {$op}";
                }
            }
            return $errors;
        }
        if (is_array($expected)) {
            if (!is_array($actual)) {
                return ["{$path}: expected an array, got " . self::js($actual)];
            }
            if (count($actual) !== count($expected)) {
                return ["{$path}: expected " . count($expected) . ' items, got ' . count($actual)];
            }
            $errors = [];
            foreach ($expected as $i => $x) {
                $errors = [...$errors, ...self::match($actual[$i], $x, "{$path}[{$i}]")];
            }
            return $errors;
        }
        if ($expected instanceof \stdClass) {
            if (!$actual instanceof \stdClass || $actual === self::missing()) {
                return ["{$path}: expected an object, got " . self::js($actual)];
            }
            $errors = [];
            foreach (get_object_vars($expected) as $k => $x) {
                $a = property_exists($actual, (string) $k) ? $actual->{$k} : self::missing();
                $errors = [...$errors, ...self::match($a, $x, "{$path}.{$k}")];
            }
            return $errors;
        }
        if ($actual !== self::missing() && self::typeOf($actual) === self::typeOf($expected) && self::scalarEqual($actual, $expected)) {
            return [];
        }
        return ["{$path}: expected " . self::js($expected) . ', got ' . self::js($actual)];
    }

    /**
     * Request-log assertion.
     *
     * @param list<\stdClass> $log
     * @return list<string>
     */
    public static function matchRequests(array $log, \stdClass $spec): array
    {
        $exact = $spec->exact ?? true;
        $relevant = ($spec->includeTargetsLookups ?? false)
            ? $log
            : array_values(array_filter($log, static fn (\stdClass $r): bool => !($r->method === 'GET' && $r->path === '/api/v1/targets')));
        $errors = [];
        $matched = [];
        foreach ($spec->calls ?? [] as $call) {
            $hits = 0;
            foreach ($relevant as $i => $r) {
                if ($r->method !== $call->method || $r->path !== $call->path) {
                    continue;
                }
                if (isset($call->server) && ($r->server ?? null) !== $call->server) {
                    continue;
                }
                $ok = true;
                foreach (['query', 'headers', 'body'] as $key) {
                    if (property_exists($call, $key)) {
                        $actual = property_exists($r, $key) ? $r->{$key} : self::missing();
                        if (self::match($actual, $call->{$key}) !== []) {
                            $ok = false;
                            break;
                        }
                    }
                }
                if ($ok) {
                    $matched[$i] = true;
                    $hits++;
                }
            }
            $label = "{$call->method} {$call->path}" . (isset($call->server) ? " ({$call->server})" : '');
            if (isset($call->count) && $hits !== $call->count) {
                $errors[] = "{$label}: expected {$call->count} matching request(s), got {$hits}";
            }
            if (isset($call->min) && $hits < $call->min) {
                $errors[] = "{$label}: expected at least {$call->min}, got {$hits}";
            }
            if (isset($call->max) && $hits > $call->max) {
                $errors[] = "{$label}: expected at most {$call->max}, got {$hits}";
            }
            if (!isset($call->count) && !isset($call->min) && !isset($call->max) && $hits < 1) {
                $errors[] = "{$label}: expected at least 1, got 0";
            }
        }
        if ($exact) {
            foreach ($relevant as $i => $r) {
                if (!isset($matched[$i])) {
                    $server = isset($r->server) ? " ({$r->server})" : '';
                    $errors[] = "unexpected request {$r->method} {$r->path}{$server} " . self::js($r->query ?? null);
                }
            }
        }
        return $errors;
    }

    /** Parse a query string into an object of decoded values (last value wins). */
    public static function parseQuery(string $query): \stdClass
    {
        $out = new \stdClass();
        if ($query === '') {
            return $out;
        }
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
            $out->{urldecode($k)} = urldecode($v);
        }
        return $out;
    }

    private static function isOperator(mixed $m): bool
    {
        if (!$m instanceof \stdClass) {
            return false;
        }
        foreach (array_keys(get_object_vars($m)) as $k) {
            if (str_starts_with((string) $k, '$')) {
                return true;
            }
        }
        return false;
    }

    private static function typeOf(mixed $v): string
    {
        return match (true) {
            $v === null => 'null',
            is_bool($v) => 'boolean',
            is_int($v), is_float($v) => 'number',
            is_string($v) => 'string',
            is_array($v) => 'array',
            default => 'object',
        };
    }

    private static function scalarEqual(mixed $a, mixed $b): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return (float) $a === (float) $b;
        }
        return $a === $b;
    }

    private static function deepEqual(mixed $a, mixed $b): bool
    {
        if (self::typeOf($a) !== self::typeOf($b)) {
            return false;
        }
        if (is_array($a)) {
            if (count($a) !== count($b)) {
                return false;
            }
            foreach ($a as $i => $x) {
                if (!self::deepEqual($x, $b[$i])) {
                    return false;
                }
            }
            return true;
        }
        if ($a instanceof \stdClass) {
            $av = get_object_vars($a);
            $bv = get_object_vars($b);
            $ak = array_keys($av);
            $bk = array_keys($bv);
            sort($ak);
            sort($bk);
            if ($ak !== $bk) {
                return false;
            }
            foreach ($av as $k => $x) {
                if (!self::deepEqual($x, $bv[$k])) {
                    return false;
                }
            }
            return true;
        }
        return self::scalarEqual($a, $b);
    }

    private static function js(mixed $v): string
    {
        if ($v === self::missing()) {
            return 'undefined';
        }
        return (string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
