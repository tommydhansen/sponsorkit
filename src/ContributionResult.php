<?php

declare(strict_types=1);

namespace Sponsorkit;

use Sponsorkit\Internal\Read;

/**
 * What the current user has contributed to the configured targets (SPEC §5.1).
 *
 * The helper methods filter {@see $contributions}; they never sum across providers or currencies.
 * `json_encode($result)` produces the camelCase wire form.
 */
final class ContributionResult implements \JsonSerializable
{
    /**
     * @param list<string> $targets
     * @param list<Contribution> $contributions
     * @param list<string>|null $unavailable
     */
    public function __construct(
        public readonly bool $signedIn,
        public readonly bool $disabled,
        public readonly bool $mock,
        /** Canonical target strings, e.g. `["github:octocat"]`. */
        public readonly array $targets,
        public readonly ?Supporter $supporter,
        public readonly array $contributions,
        public readonly ?string $fetchedAt,
        /** Some provider could not be reached; its data (if any) comes from the local cache. */
        public readonly bool $stale,
        /** The whole result was served from the local cache. */
        public readonly bool $fromCache,
        /** Providers the API could not query (API results only). */
        public readonly ?array $unavailable = null,
    ) {
    }

    /** @return list<Contribution> Contributions whose status is `active`. */
    public function active(): array
    {
        return $this->filter(static fn (Contribution $c): bool => $c->status === 'active');
    }

    /** @return list<Contribution> Recurring contributions (any status). */
    public function recurring(): array
    {
        return $this->filter(static fn (Contribution $c): bool => $c->kind === 'recurring');
    }

    /** @return list<Contribution> One-time contributions (any status). */
    public function oneTime(): array
    {
        return $this->filter(static fn (Contribution $c): bool => $c->kind === 'one_time');
    }

    /** @return list<Contribution> Contributions made through `$provider`. */
    public function byProvider(string $provider): array
    {
        return $this->filter(static fn (Contribution $c): bool => $c->provider === $provider);
    }

    /** @return list<Contribution> Contributions the user made directly (excludes organization sponsorships). */
    public function direct(): array
    {
        return $this->filter(static fn (Contribution $c): bool => $c->via === 'direct');
    }

    /**
     * A copy with some fields replaced, e.g. `$r->with(stale: true)`.
     *
     * @param mixed ...$changes Named constructor arguments.
     */
    public function with(mixed ...$changes): self
    {
        return new self(...array_merge([
            'signedIn' => $this->signedIn,
            'disabled' => $this->disabled,
            'mock' => $this->mock,
            'targets' => $this->targets,
            'supporter' => $this->supporter,
            'contributions' => $this->contributions,
            'fetchedAt' => $this->fetchedAt,
            'stale' => $this->stale,
            'fromCache' => $this->fromCache,
            'unavailable' => $this->unavailable,
        ], $changes));
    }

    /** Parse the camelCase JSON form. @throws \UnexpectedValueException */
    public static function fromArray(mixed $data): self
    {
        $d = Read::obj($data, 'result');
        $targets = Read::list($d['targets'] ?? null, 'targets');
        foreach ($targets as $t) {
            if (!is_string($t)) {
                throw new \UnexpectedValueException('targets must be a list of strings');
            }
        }
        /** @var list<string> $targets */
        $contributions = Read::list($d['contributions'] ?? null, 'contributions');
        $unavailable = $d['unavailable'] ?? null;
        if ($unavailable !== null) {
            $unavailable = Read::list($unavailable, 'unavailable');
            foreach ($unavailable as $p) {
                if (!in_array($p, Target::PROVIDERS, true)) {
                    throw new \UnexpectedValueException('unavailable must be a list of providers');
                }
            }
            /** @var list<string> $unavailable */
        }
        return new self(
            Read::bool($d, 'signedIn'),
            Read::bool($d, 'disabled'),
            Read::bool($d, 'mock'),
            $targets,
            isset($d['supporter']) ? Supporter::fromArray($d['supporter']) : null,
            array_map(Contribution::fromArray(...), $contributions),
            Read::optStr($d, 'fetchedAt'),
            Read::bool($d, 'stale'),
            Read::bool($d, 'fromCache'),
            $unavailable,
        );
    }

    /** The camelCase JSON form (`unavailable` is omitted when null). @return array<string, mixed> */
    public function toArray(): array
    {
        $out = [
            'signedIn' => $this->signedIn,
            'disabled' => $this->disabled,
            'mock' => $this->mock,
            'targets' => $this->targets,
            'supporter' => $this->supporter?->toArray(),
            'contributions' => array_map(static fn (Contribution $c): array => $c->toArray(), $this->contributions),
            'fetchedAt' => $this->fetchedAt,
            'stale' => $this->stale,
            'fromCache' => $this->fromCache,
        ];
        if ($this->unavailable !== null) {
            $out['unavailable'] = $this->unavailable;
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * @param \Closure(Contribution): bool $keep
     * @return list<Contribution>
     */
    private function filter(\Closure $keep): array
    {
        return array_values(array_filter($this->contributions, $keep));
    }
}
