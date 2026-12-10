<?php

declare(strict_types=1);

namespace Sponsorkit;

use Sponsorkit\Internal\Read;

/** A provider tier. */
final class Tier implements \JsonSerializable
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
    ) {
    }

    /** Parse the JSON form. @throws \UnexpectedValueException */
    public static function fromArray(mixed $data): self
    {
        $d = Read::obj($data, 'tier');
        return new self(Read::str($d, 'id'), Read::str($d, 'name'));
    }

    /** @return array{id: string, name: string} */
    public function toArray(): array
    {
        return ['id' => $this->id, 'name' => $this->name];
    }

    /** @return array{id: string, name: string} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
