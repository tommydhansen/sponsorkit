<?php

declare(strict_types=1);

namespace Sponsorkit\Internal;

use Sponsorkit\SponsorkitError;

/**
 * State that lives for one process (PROTOCOL §7 `restart`): reset by
 * {@see \Sponsorkit\Sponsorkit::resetProcessState()}.
 *
 * @internal
 */
final class ProcessState
{
    /** @var array<string, true> Nag runs already counted, keyed by storage, targets and nag id. */
    public static array $nagCounted = [];
    /** @var array<string, SponsorkitError|true> Dev-time existence check outcome per (API, targets). */
    public static array $devChecks = [];
    /** @var array<string, float> `Retry-After` deadline (unix seconds) per (API, targets). */
    public static array $retryUntil = [];

    private function __construct()
    {
    }

    public static function reset(): void
    {
        self::$nagCounted = [];
        self::$devChecks = [];
        self::$retryUntil = [];
    }
}
