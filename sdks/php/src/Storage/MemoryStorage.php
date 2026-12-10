<?php

declare(strict_types=1);

namespace Sponsorkit\Storage;

/** In-memory storage: nothing touches the disk. Useful for tests, workers and ephemeral environments. */
final class MemoryStorage implements Storage
{
    /** @var array<string, string> */
    private array $data = [];

    public function read(string $key): ?string
    {
        return $this->data[$key] ?? null;
    }

    public function write(string $key, string $data): void
    {
        $this->data[$key] = $data;
    }

    public function delete(string $key): void
    {
        unset($this->data[$key]);
    }
}
