<?php

declare(strict_types=1);

namespace Sponsorkit\Storage;

/**
 * A key/value store for the SDK's state (PROTOCOL §8). Keys are `targets_hash` values; values are
 * JSON text.
 *
 * Implement this to keep Sponsorkit's state somewhere else (for example an OS keychain, a database
 * row or a cache). {@see write()} must be atomic: a concurrent {@see read()} sees either the old or
 * the new value, never a partial one.
 */
interface Storage
{
    /** The stored JSON text, or null if nothing is stored. */
    public function read(string $key): ?string;

    /** Atomically replace the stored JSON text. Throw on failure. */
    public function write(string $key, string $data): void;

    /** Remove the stored value, if any. Throw on failure. */
    public function delete(string $key): void;
}
