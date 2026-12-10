<?php

declare(strict_types=1);

namespace Sponsorkit;

use Sponsorkit\Internal\Read;

/** An amount in minor units (cents) and an uppercase ISO 4217 currency. Never converted or summed. */
final class Money implements \JsonSerializable
{
    public function __construct(
        /** Minor units, e.g. 500 for $5.00. */
        public readonly int $value,
        /** Uppercase ISO 4217 code, e.g. `USD`. */
        public readonly string $currency,
    ) {
    }

    /** Parse the JSON form. @throws \UnexpectedValueException */
    public static function fromArray(mixed $data): self
    {
        $d = Read::obj($data, 'amount');
        if (!isset($d['value']) || !is_int($d['value'])) {
            throw new \UnexpectedValueException('amount value must be an integer');
        }
        return new self($d['value'], Read::str($d, 'currency'));
    }

    /** @return array{value: int, currency: string} */
    public function toArray(): array
    {
        return ['value' => $this->value, 'currency' => $this->currency];
    }

    /** @return array{value: int, currency: string} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
