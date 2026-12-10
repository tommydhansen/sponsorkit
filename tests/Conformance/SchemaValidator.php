<?php

declare(strict_types=1);

namespace Sponsorkit\Tests\Conformance;

/**
 * The JSON Schema (2020-12) subset the conformance kit's `storage-file.schema.json` uses:
 * type, properties, required, additionalProperties, propertyNames, items, anyOf, const, enum,
 * pattern, minimum and maximum. `format` is an annotation and is not asserted.
 */
final class SchemaValidator
{
    /** @return list<string> Errors; empty means valid. */
    public static function validate(mixed $data, \stdClass $schema, string $path = '$'): array
    {
        $errors = [];
        if (isset($schema->anyOf)) {
            $ok = false;
            foreach ($schema->anyOf as $option) {
                if (self::validate($data, $option, $path) === []) {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) {
                $errors[] = "{$path}: matches none of anyOf";
            }
        }
        if (isset($schema->type) && !self::isType($data, $schema->type)) {
            return [...$errors, "{$path}: expected type " . json_encode($schema->type)];
        }
        if (property_exists($schema, 'const') && !self::equal($data, $schema->const)) {
            $errors[] = "{$path}: expected const " . json_encode($schema->const);
        }
        if (isset($schema->enum)) {
            $in = false;
            foreach ($schema->enum as $v) {
                $in = $in || self::equal($data, $v);
            }
            if (!$in) {
                $errors[] = "{$path}: not in enum";
            }
        }
        if (is_string($data) && isset($schema->pattern) && preg_match('/' . str_replace('/', '\/', $schema->pattern) . '/u', $data) !== 1) {
            $errors[] = "{$path}: does not match pattern {$schema->pattern}";
        }
        if ((is_int($data) || is_float($data)) && isset($schema->minimum) && $data < $schema->minimum) {
            $errors[] = "{$path}: below minimum";
        }
        if ((is_int($data) || is_float($data)) && isset($schema->maximum) && $data > $schema->maximum) {
            $errors[] = "{$path}: above maximum";
        }
        if ($data instanceof \stdClass) {
            $props = isset($schema->properties) ? get_object_vars($schema->properties) : [];
            foreach ($schema->required ?? [] as $key) {
                if (!property_exists($data, $key)) {
                    $errors[] = "{$path}: missing required {$key}";
                }
            }
            foreach (get_object_vars($data) as $key => $value) {
                $key = (string) $key;
                if (isset($schema->propertyNames)) {
                    $errors = [...$errors, ...self::validate($key, $schema->propertyNames, "{$path}.{$key}(name)")];
                }
                if (array_key_exists($key, $props)) {
                    $errors = [...$errors, ...self::validate($value, $props[$key], "{$path}.{$key}")];
                } elseif (isset($schema->additionalProperties)) {
                    if ($schema->additionalProperties === false) {
                        $errors[] = "{$path}: unexpected property {$key}";
                    } elseif ($schema->additionalProperties instanceof \stdClass) {
                        $errors = [...$errors, ...self::validate($value, $schema->additionalProperties, "{$path}.{$key}")];
                    }
                }
            }
        }
        if (is_array($data) && isset($schema->items) && $schema->items instanceof \stdClass) {
            foreach ($data as $i => $item) {
                $errors = [...$errors, ...self::validate($item, $schema->items, "{$path}[{$i}]")];
            }
        }
        return $errors;
    }

    /** @param string|list<string> $type */
    private static function isType(mixed $data, string|array $type): bool
    {
        foreach ((array) $type as $t) {
            $ok = match ($t) {
                'object' => $data instanceof \stdClass,
                'array' => is_array($data),
                'string' => is_string($data),
                'number' => is_int($data) || is_float($data),
                'integer' => is_int($data) || (is_float($data) && floor($data) === $data),
                'boolean' => is_bool($data),
                'null' => $data === null,
                default => false,
            };
            if ($ok) {
                return true;
            }
        }
        return false;
    }

    private static function equal(mixed $a, mixed $b): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return (float) $a === (float) $b;
        }
        return json_encode($a) === json_encode($b);
    }
}
