<?php

declare(strict_types=1);

namespace Sponsorkit;

/**
 * The cancellation primitive of {@see Sponsorkit::signIn()} and {@see Sponsorkit::openCheckout()}.
 *
 * PHP has no threads, so the SDK polls {@see isCancelled()} (about every 50 ms) while it waits for
 * the browser, the paste-back prompt or a new contribution. {@see CancellationToken} is the
 * ready-made implementation.
 */
interface Cancellation
{
    public function isCancelled(): bool;
}
