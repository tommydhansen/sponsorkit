<?php

declare(strict_types=1);

namespace Sponsorkit\Internal;

use Sponsorkit\ContributionResult;

/**
 * The parsed storage file (PROTOCOL §8). Unknown top-level keys are preserved.
 *
 * @internal
 */
final class StoredState
{
    public ?string $sessionToken = null;
    public ?ContributionResult $cache = null;
    public ?string $cacheStoredAt = null;
    /** @var array<string, array{runs: int, lastShown: ?string}> */
    public array $nags = [];
    /** @var array<string, mixed> */
    public array $extra = [];

    /** Parse a storage document. Never throws: anything malformed counts as absent (PROTOCOL §7.0). */
    public static function parse(?string $text): self
    {
        $state = new self();
        if ($text === null || $text === '') {
            return $state;
        }
        $data = Util::decode($text);
        if (!Util::isObject($data) || ($data['v'] ?? null) !== 1) {
            return $state;
        }
        /** @var array<string, mixed> $data */
        foreach ($data as $k => $v) {
            if (!in_array($k, ['v', 'sessionToken', 'cache', 'nags'], true)) {
                $state->extra[(string) $k] = $v;
            }
        }
        if (Util::isSessionToken($data['sessionToken'] ?? null)) {
            $state->sessionToken = $data['sessionToken'];
        }
        $cache = $data['cache'] ?? null;
        if (Util::isObject($cache) && is_string($cache['storedAt'] ?? null) && Util::parseIso($cache['storedAt']) !== null) {
            try {
                $state->cache = ContributionResult::fromArray($cache['result'] ?? null);
                $state->cacheStoredAt = $cache['storedAt'];
            } catch (\Throwable) {
                // A malformed cache entry is ignored, never thrown.
            }
        }
        $nags = $data['nags'] ?? null;
        if (Util::isObject($nags)) {
            foreach ($nags as $id => $n) {
                if (!Util::isObject($n)) {
                    continue;
                }
                $runs = $n['runs'] ?? null;
                $last = $n['lastShown'] ?? null;
                $state->nags[(string) $id] = [
                    'runs' => is_int($runs) && $runs >= 0 ? $runs : 0,
                    'lastShown' => is_string($last) && Util::parseIso($last) !== null ? $last : null,
                ];
            }
        }
        return $state;
    }

    public function dump(): string
    {
        $out = $this->extra;
        $out['v'] = 1;
        if ($this->sessionToken !== null) {
            $out['sessionToken'] = $this->sessionToken;
        }
        if ($this->cache !== null && $this->cacheStoredAt !== null) {
            $out['cache'] = ['result' => $this->cache->toArray(), 'storedAt' => $this->cacheStoredAt];
        }
        if ($this->nags !== []) {
            // An object even when every nag id looks numeric.
            $out['nags'] = (object) $this->nags;
        }
        return Util::json((object) $out);
    }

    public function isEmpty(): bool
    {
        return $this->sessionToken === null && $this->cache === null && $this->nags === [] && $this->extra === [];
    }
}
