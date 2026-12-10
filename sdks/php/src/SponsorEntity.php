<?php

declare(strict_types=1);

namespace Sponsorkit;

use Sponsorkit\Internal\Read;

/** Who pays: the signed-in user or an organization they belong to. */
final class SponsorEntity implements \JsonSerializable
{
    public function __construct(
        /** `user` or `organization`. */
        public readonly string $type,
        /** `github` or `open-collective`. */
        public readonly string $provider,
        public readonly string $id,
        public readonly ?string $handle,
    ) {
    }

    /** Parse the JSON form. @throws \UnexpectedValueException */
    public static function fromArray(mixed $data): self
    {
        $d = Read::obj($data, 'sponsor');
        return new self(
            Read::enum($d, 'type', ['user', 'organization']),
            Read::enum($d, 'provider', Target::PROVIDERS),
            Read::str($d, 'id'),
            Read::optStr($d, 'handle'),
        );
    }

    /** @return array{type: string, provider: string, id: string, handle: ?string} */
    public function toArray(): array
    {
        return ['type' => $this->type, 'provider' => $this->provider, 'id' => $this->id, 'handle' => $this->handle];
    }

    /** @return array{type: string, provider: string, id: string, handle: ?string} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
