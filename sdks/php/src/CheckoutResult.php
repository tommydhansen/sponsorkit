<?php

declare(strict_types=1);

namespace Sponsorkit;

/**
 * The outcome of {@see Sponsorkit::openCheckout()}.
 *
 * `status` is `contributed` when a new or changed contribution was detected, else `unknown`
 * (timeout or cancellation; the supporter may still have paid).
 */
final class CheckoutResult implements \JsonSerializable
{
    public const CONTRIBUTED = 'contributed';
    public const UNKNOWN = 'unknown';

    public function __construct(
        public readonly string $status,
        public readonly ?Contribution $contribution = null,
    ) {
    }

    /** `['status' => ...]` plus `contribution` when one was detected. @return array<string, mixed> */
    public function toArray(): array
    {
        $out = ['status' => $this->status];
        if ($this->contribution !== null) {
            $out['contribution'] = $this->contribution->toArray();
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
