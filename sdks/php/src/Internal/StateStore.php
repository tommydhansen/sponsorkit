<?php

declare(strict_types=1);

namespace Sponsorkit\Internal;

use Sponsorkit\Storage\Storage;

/**
 * Read-modify-write access to one target set's stored state.
 *
 * @internal
 */
final class StateStore
{
    public function __construct(
        public readonly Storage $storage,
        public readonly string $key,
    ) {
    }

    /** The stored state; reading never throws (PROTOCOL §7.0). */
    public function read(): StoredState
    {
        try {
            return StoredState::parse($this->storage->read($this->key));
        } catch (\Throwable) {
            return new StoredState();
        }
    }

    /** Whether anything is stored (throws when the storage fails). */
    public function exists(): bool
    {
        return $this->storage->read($this->key) !== null;
    }

    /**
     * Apply `$fn` to the freshly read state and write it back. Nothing is written when `$fn`
     * returns `false`. Throws when the storage fails.
     *
     * @param callable(StoredState): (bool|null) $fn
     */
    public function update(callable $fn): StoredState
    {
        $state = $this->read();
        if ($fn($state) !== false) {
            $this->storage->write($this->key, $state->dump());
        }
        return $state;
    }
}
