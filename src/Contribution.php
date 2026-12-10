<?php

declare(strict_types=1);

namespace Sponsorkit;

use Sponsorkit\Internal\Read;

/** A sponsorship (GitHub) or order (Open Collective) to one of the targets (SPEC §5.1). */
final class Contribution implements \JsonSerializable
{
    /** Status values (SPEC §5.2). Unknown provider values map to `pending`. */
    public const STATUSES = ['active', 'paused', 'cancelled', 'paid', 'refunded', 'disputed', 'failed', 'pending'];
    /** Frequencies. */
    public const FREQUENCIES = ['one_time', 'monthly', 'yearly'];

    /**
     * @param list<string> $flags
     */
    public function __construct(
        /** Stable id, `con_<provider>_…`. */
        public readonly string $id,
        /** `github` or `open-collective`. */
        public readonly string $provider,
        /** Target string, e.g. `github:octocat`. */
        public readonly string $target,
        public readonly SponsorEntity $sponsor,
        /** `direct` or `organization`. */
        public readonly string $via,
        /** `recurring` or `one_time`. */
        public readonly string $kind,
        /** `one_time`, `monthly` or `yearly`. */
        public readonly string $frequency,
        /** One of {@see STATUSES}. */
        public readonly string $status,
        /** Minor units. Never converted or summed across currencies. */
        public readonly Money $amount,
        public readonly ?Tier $tier,
        /** E.g. `via_patreon`. */
        public readonly array $flags,
        /** The provider marks it private/incognito. */
        public readonly bool $private,
        public readonly ?string $startedAt,
        public readonly ?string $endedAt,
        /** Open Collective only. */
        public readonly ?string $lastChargedAt,
        /** Open Collective only. */
        public readonly ?string $nextChargeAt,
        /** Open Collective only. */
        public readonly ?Money $totalContributed,
    ) {
    }

    /** Parse the camelCase JSON form. @throws \UnexpectedValueException */
    public static function fromArray(mixed $data): self
    {
        $d = Read::obj($data, 'contribution');
        $flags = Read::list($d['flags'] ?? [], 'flags');
        foreach ($flags as $f) {
            if (!is_string($f)) {
                throw new \UnexpectedValueException('flags must be a list of strings');
            }
        }
        /** @var list<string> $flags */
        $status = $d['status'] ?? null;
        if (!array_key_exists('sponsor', $d) || !array_key_exists('amount', $d)) {
            throw new \UnexpectedValueException('contribution needs sponsor and amount');
        }
        return new self(
            Read::str($d, 'id'),
            Read::enum($d, 'provider', Target::PROVIDERS),
            Read::str($d, 'target'),
            SponsorEntity::fromArray($d['sponsor']),
            Read::enum($d, 'via', ['direct', 'organization']),
            Read::enum($d, 'kind', ['recurring', 'one_time']),
            Read::enum($d, 'frequency', self::FREQUENCIES),
            // Unknown provider statuses map to "pending" (SPEC §5.2).
            is_string($status) && in_array($status, self::STATUSES, true) ? $status : 'pending',
            Money::fromArray($d['amount']),
            isset($d['tier']) ? Tier::fromArray($d['tier']) : null,
            $flags,
            Read::bool($d, 'private'),
            Read::optStr($d, 'startedAt'),
            Read::optStr($d, 'endedAt'),
            Read::optStr($d, 'lastChargedAt'),
            Read::optStr($d, 'nextChargeAt'),
            isset($d['totalContributed']) ? Money::fromArray($d['totalContributed']) : null,
        );
    }

    /** The camelCase JSON form. @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'provider' => $this->provider,
            'target' => $this->target,
            'sponsor' => $this->sponsor->toArray(),
            'via' => $this->via,
            'kind' => $this->kind,
            'frequency' => $this->frequency,
            'status' => $this->status,
            'amount' => $this->amount->toArray(),
            'tier' => $this->tier?->toArray(),
            'flags' => $this->flags,
            'private' => $this->private,
            'startedAt' => $this->startedAt,
            'endedAt' => $this->endedAt,
            'lastChargedAt' => $this->lastChargedAt,
            'nextChargeAt' => $this->nextChargeAt,
            'totalContributed' => $this->totalContributed?->toArray(),
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
