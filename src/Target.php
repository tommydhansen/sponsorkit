<?php

declare(strict_types=1);

namespace Sponsorkit;

/**
 * A normalized target: an account a maintainer receives contributions on (PROTOCOL §1).
 *
 * `github:<login>` or `open-collective:<slug>`; the account is lowercased and trimmed.
 */
final class Target implements \Stringable
{
    public const GITHUB = 'github';
    public const OPEN_COLLECTIVE = 'open-collective';
    /** The supported providers. */
    public const PROVIDERS = [self::GITHUB, self::OPEN_COLLECTIVE];

    private const GITHUB_LOGIN = '/^[a-z0-9](?:[a-z0-9]|-(?=[a-z0-9])){0,38}$/D';
    private const OC_SLUG = '/^[a-z0-9][a-z0-9-]{0,254}$/D';

    private function __construct(
        /** `github` or `open-collective`. */
        public readonly string $provider,
        /** The normalized account (login or slug). */
        public readonly string $account,
    ) {
    }

    /**
     * Validate and normalize one target.
     *
     * @throws SponsorkitError invalid_config
     */
    public static function of(string $provider, mixed $account): self
    {
        if (!in_array($provider, self::PROVIDERS, true)) {
            throw new SponsorkitError(SponsorkitError::INVALID_CONFIG, "Unknown provider \"{$provider}\"");
        }
        if (!is_string($account)) {
            throw new SponsorkitError(SponsorkitError::INVALID_CONFIG, "The {$provider} account must be a string");
        }
        $a = strtolower(trim($account));
        $pattern = $provider === self::GITHUB ? self::GITHUB_LOGIN : self::OC_SLUG;
        if (preg_match($pattern, $a) !== 1) {
            throw new SponsorkitError(SponsorkitError::INVALID_CONFIG, "Invalid {$provider} account \"{$account}\"");
        }
        return new self($provider, $a);
    }

    /**
     * Parse `"github:octocat"`.
     *
     * @throws SponsorkitError invalid_config
     */
    public static function parse(string $value): self
    {
        $colon = strpos($value, ':');
        if ($colon === false || $colon === 0) {
            throw new SponsorkitError(SponsorkitError::INVALID_CONFIG, "Invalid target \"{$value}\"");
        }
        return self::of(substr($value, 0, $colon), substr($value, $colon + 1));
    }

    /**
     * Deduplicate and sort a target set (byte-wise by string form); at least one target, at most
     * one per provider.
     *
     * @param iterable<Target> $targets
     * @return list<Target>
     * @throws SponsorkitError invalid_config
     */
    public static function canonical(iterable $targets): array
    {
        $byString = [];
        foreach ($targets as $t) {
            $byString[(string) $t] = $t;
        }
        uksort($byString, static fn ($a, $b): int => strcmp((string) $a, (string) $b));
        $ordered = array_values($byString);
        if ($ordered === []) {
            throw new SponsorkitError(
                SponsorkitError::INVALID_CONFIG,
                'At least one target (github or openCollective) is required',
            );
        }
        $providers = array_unique(array_map(static fn (Target $t): string => $t->provider, $ordered));
        if (count($providers) !== count($ordered)) {
            throw new SponsorkitError(SponsorkitError::INVALID_CONFIG, 'At most one target per provider is supported');
        }
        return $ordered;
    }

    /**
     * A canonical target set from a GitHub login and/or an Open Collective slug (empty = unset).
     *
     * @return list<Target>
     * @throws SponsorkitError invalid_config
     */
    public static function fromOptions(?string $github = null, ?string $openCollective = null): array
    {
        $out = [];
        if ($github !== null && $github !== '') {
            $out[] = self::of(self::GITHUB, $github);
        }
        if ($openCollective !== null && $openCollective !== '') {
            $out[] = self::of(self::OPEN_COLLECTIVE, $openCollective);
        }
        return self::canonical($out);
    }

    /**
     * Accept `['github' => ..., 'openCollective' => ...]`, a target param such as
     * `"github:x,open-collective:y"`, or a list of target strings / {@see Target}s.
     *
     * @param array<array-key, mixed>|string $targets
     * @return list<Target>
     * @throws SponsorkitError invalid_config
     */
    public static function coerce(array|string $targets): array
    {
        if (is_string($targets)) {
            return self::canonical(array_map(
                self::parse(...),
                array_values(array_filter(explode(',', $targets), static fn (string $p): bool => $p !== '')),
            ));
        }
        if (array_is_list($targets) && $targets !== []) {
            return self::canonical(array_map(static function (mixed $t): Target {
                if ($t instanceof Target) {
                    return $t;
                }
                if (!is_string($t)) {
                    throw new SponsorkitError(SponsorkitError::INVALID_CONFIG, 'Targets must be strings such as "github:octocat"');
                }
                return Target::parse($t);
            }, $targets));
        }
        $unknown = array_diff(array_keys($targets), ['github', 'openCollective']);
        if ($unknown !== []) {
            throw new SponsorkitError(
                SponsorkitError::INVALID_CONFIG,
                'Unknown target option(s): ' . implode(', ', $unknown) . '; use github and openCollective',
            );
        }
        foreach (['github', 'openCollective'] as $k) {
            if (isset($targets[$k]) && !is_string($targets[$k])) {
                throw new SponsorkitError(SponsorkitError::INVALID_CONFIG, "The {$k} target must be a string");
            }
        }
        return self::fromOptions($targets['github'] ?? null, $targets['openCollective'] ?? null);
    }

    /**
     * The canonical target param: the canonical set joined with `,`.
     *
     * @param iterable<Target> $targets
     */
    public static function param(iterable $targets): string
    {
        return implode(',', array_map('strval', self::canonical($targets)));
    }

    /**
     * `targets_hash`: lowercase hex SHA-256 of the UTF-8 target param (keys local storage).
     *
     * @param iterable<Target> $targets
     */
    public static function hash(iterable $targets): string
    {
        return hash('sha256', self::param($targets));
    }

    public function __toString(): string
    {
        return "{$this->provider}:{$this->account}";
    }
}
