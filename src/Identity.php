<?php

declare(strict_types=1);

namespace Sponsorkit;

use Sponsorkit\Internal\Read;

/** A provider account the supporter signed in with. */
final class Identity implements \JsonSerializable
{
    public function __construct(
        /** `github` or `open-collective`. */
        public readonly string $provider,
        public readonly string $id,
        public readonly ?string $handle,
        /** The provider token expired; `signIn(provider: ...)` reconnects it. */
        public readonly bool $needsReconnect,
    ) {
    }

    /** Parse the JSON form. @throws \UnexpectedValueException */
    public static function fromArray(mixed $data): self
    {
        $d = Read::obj($data, 'identity');
        return new self(
            Read::enum($d, 'provider', Target::PROVIDERS),
            Read::str($d, 'id'),
            Read::optStr($d, 'handle'),
            Read::bool($d, 'needsReconnect'),
        );
    }

    /** @return array{provider: string, id: string, handle: ?string, needsReconnect: bool} */
    public function toArray(): array
    {
        return [
            'provider' => $this->provider,
            'id' => $this->id,
            'handle' => $this->handle,
            'needsReconnect' => $this->needsReconnect,
        ];
    }

    /** @return array{provider: string, id: string, handle: ?string, needsReconnect: bool} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
