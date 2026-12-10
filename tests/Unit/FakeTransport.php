<?php

declare(strict_types=1);

namespace Sponsorkit\Tests\Unit;

use Sponsorkit\Http\HttpResponse;
use Sponsorkit\Http\HttpTransport;
use Sponsorkit\Http\TransportException;

/** A scripted transport: each call pops the next response (or throws when it is an exception). */
final class FakeTransport implements HttpTransport
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: ?string}> */
    public array $requests = [];

    /** @param list<HttpResponse|TransportException> $responses */
    public function __construct(private array $responses = [])
    {
    }

    public function push(HttpResponse|TransportException $response): void
    {
        $this->responses[] = $response;
    }

    /** @param array<string, string> $headers */
    public static function json(int $status, mixed $body, array $headers = []): HttpResponse
    {
        return new HttpResponse($status, $headers + ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): HttpResponse
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        $next = array_shift($this->responses);
        if ($next === null) {
            throw new \LogicException("unexpected request {$method} {$url}");
        }
        if ($next instanceof TransportException) {
            throw $next;
        }
        return $next;
    }
}
