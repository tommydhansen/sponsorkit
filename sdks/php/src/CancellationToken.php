<?php

declare(strict_types=1);

namespace Sponsorkit;

use Sponsorkit\Internal\Util;

/**
 * A {@see Cancellation} you cancel by calling {@see cancel()} (for example from a signal handler)
 * or that cancels itself after a delay.
 *
 * ```php
 * pcntl_async_signals(true);
 * $cancel = new CancellationToken();
 * pcntl_signal(SIGINT, fn () => $cancel->cancel());
 * $sk->signIn(cancel: $cancel);
 *
 * $sk->openCheckout(cancel: CancellationToken::afterSeconds(120));
 * ```
 */
final class CancellationToken implements Cancellation
{
    private bool $cancelled = false;
    private ?float $deadline = null;

    /** A token that cancels itself `$seconds` from now (monotonic clock). */
    public static function afterSeconds(float $seconds): self
    {
        $token = new self();
        $token->deadline = Util::monotonic() + $seconds;
        return $token;
    }

    public function cancel(): void
    {
        $this->cancelled = true;
    }

    public function isCancelled(): bool
    {
        if (!$this->cancelled && $this->deadline !== null && Util::monotonic() >= $this->deadline) {
            $this->cancelled = true;
        }
        return $this->cancelled;
    }
}
