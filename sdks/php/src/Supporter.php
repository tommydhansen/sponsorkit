<?php

declare(strict_types=1);

namespace Sponsorkit;

use Sponsorkit\Internal\Read;

/** The signed-in supporter. `id` is pairwise: stable per (target set, first identity). */
final class Supporter implements \JsonSerializable
{
    /**
     * @param list<Identity> $identities
     */
    public function __construct(
        public readonly string $id,
        public readonly array $identities,
    ) {
    }

    /** Parse the JSON form. @throws \UnexpectedValueException */
    public static function fromArray(mixed $data): self
    {
        $d = Read::obj($data, 'supporter');
        $ids = Read::list($d['identities'] ?? null, 'identities');
        return new self(Read::str($d, 'id'), array_map(Identity::fromArray(...), $ids));
    }

    /** @return array{id: string, identities: list<array<string, mixed>>} */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'identities' => array_map(static fn (Identity $i): array => $i->toArray(), $this->identities),
        ];
    }

    /** @return array{id: string, identities: list<array<string, mixed>>} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
