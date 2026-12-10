<?php

declare(strict_types=1);

namespace Sponsorkit;

/**
 * A named nag created by {@see Sponsorkit::nag()} (SPEC §7.5).
 *
 * The run counter goes up by one per process per `id`, on the first {@see due()} call. `due()`
 * returns `predicate(result) && (runs >= every || time since last shown >= orEvery)`.
 * {@see shown()} resets the counter and records the time.
 *
 * `due()` is always false when `SPONSORKIT_DISABLE` is set, and (unless `force: true`) when
 * `SPONSORKIT_NO_NAG` or `CI` is set or the session is not interactive (stdout/stderr not a TTY, or
 * the `interactive: false` option). It never signs in.
 *
 * ```php
 * $nag = $sk->nag('my-cli', every: 10, orEvery: 'P7D');
 * if ($nag->due(fn (ContributionResult $fc) => $fc->active() === [])) {
 *     fwrite(STDERR, "Enjoying my-cli? Support it: {$sk->checkoutUrl(frequency: 'monthly')}\n");
 *     $nag->shown();
 * }
 * ```
 */
final class Nag
{
    private const DURATION = '/^P(?:(\d+(?:\.\d+)?)Y)?(?:(\d+(?:\.\d+)?)M)?(?:(\d+(?:\.\d+)?)W)?(?:(\d+(?:\.\d+)?)D)?'
        . '(?:T(?:(\d+(?:\.\d+)?)H)?(?:(\d+(?:\.\d+)?)M)?(?:(\d+(?:\.\d+)?)S)?)?$/D';

    /**
     * @internal Use {@see Sponsorkit::nag()}.
     * @param \Closure(Nag, ?callable, bool): bool $due
     * @param \Closure(Nag): void $shown
     */
    public function __construct(
        public readonly string $id,
        public readonly int $every,
        /** Seconds, or null. */
        public readonly ?float $orEvery,
        private readonly \Closure $due,
        private readonly \Closure $shown,
    ) {
    }

    /**
     * Whether to show the nag now.
     *
     * @param (callable(ContributionResult): bool)|null $predicate Receives the current result.
     * @param bool $force Bypass the TTY, `CI` and `SPONSORKIT_NO_NAG` checks (not `SPONSORKIT_DISABLE`).
     */
    public function due(?callable $predicate = null, bool $force = false): bool
    {
        return ($this->due)($this, $predicate, $force);
    }

    /** Record that the nag was shown: resets the run counter and sets `lastShown` to now. */
    public function shown(): void
    {
        ($this->shown)($this);
    }

    /**
     * Parse an ISO-8601 duration (`P7D`, `PT12H`, `P1W`, ...) into seconds. A {@see \DateInterval}
     * and a number of seconds are accepted too. Years count as 365 days and months as 30 days.
     *
     * @throws SponsorkitError invalid_config
     */
    public static function parseDuration(string|int|float|\DateInterval $value): float
    {
        if ($value instanceof \DateInterval) {
            $days = $value->days !== false ? $value->days : $value->y * 365 + $value->m * 30 + $value->d;
            $seconds = $days * 86400 + $value->h * 3600 + $value->i * 60 + $value->s + $value->f;
            return $value->invert ? -$seconds : (float) $seconds;
        }
        if (is_int($value) || is_float($value)) {
            if (!is_finite((float) $value)) {
                throw new SponsorkitError(SponsorkitError::INVALID_CONFIG, 'Invalid duration (not finite)');
            }
            return (float) $value;
        }
        $v = strtoupper(trim($value));
        $m = [];
        if ($v !== 'P' && $v !== 'PT' && !str_ends_with($v, 'T') && preg_match(self::DURATION, $v, $m) === 1) {
            $g = array_map(static fn (string $x): float => $x === '' ? 0.0 : (float) $x, array_pad(array_slice($m, 1), 7, ''));
            return ($g[0] * 365 + $g[1] * 30 + $g[2] * 7 + $g[3]) * 86400 + $g[4] * 3600 + $g[5] * 60 + $g[6];
        }
        throw new SponsorkitError(SponsorkitError::INVALID_CONFIG, "Invalid duration \"{$value}\" (expected ISO-8601, e.g. P7D)");
    }
}
