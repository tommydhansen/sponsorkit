<?php

declare(strict_types=1);

namespace Sponsorkit\Http;

/**
 * Sends one HTTP request. The default is {@see CurlTransport}; supply your own (for proxies, a
 * framework HTTP client or tests) through the `transport` option.
 *
 * Implementations must not follow redirects, and must throw {@see TransportException} when no
 * response was received (connection refused, DNS failure, timeout, ...). Every HTTP status,
 * including 4xx and 5xx, is a response.
 */
interface HttpTransport
{
    /**
     * @param array<string, string> $headers
     * @param float $timeout Seconds; 0 disables the timeout.
     * @throws TransportException
     */
    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): HttpResponse;
}
