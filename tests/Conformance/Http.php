<?php

declare(strict_types=1);

namespace Sponsorkit\Tests\Conformance;

/** A plain curl client for the test harness (no proxies). */
final class Http
{
    /**
     * @return array{0: int, 1: array<string, string>, 2: string} Status, lowercased headers, body.
     */
    public static function request(string $method, string $url, ?string $json = null, bool $follow = false): array
    {
        $ch = curl_init($url);
        $headers = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => $follow,
            CURLOPT_MAXREDIRS => 20,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_PROXY => '',
            CURLOPT_HTTPHEADER => $json === null ? ['Expect:'] : ['Expect:', 'Content-Type: application/json'],
            CURLOPT_HEADERFUNCTION => static function ($_, string $line) use (&$headers): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $headers = [];
                } elseif (($c = strpos($line, ':')) !== false) {
                    $headers[strtolower(trim(substr($line, 0, $c)))] = trim(substr($line, $c + 1));
                }
                return strlen($line);
            },
        ]);
        if ($json !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
        }
        $body = curl_exec($ch);
        if (!is_string($body)) {
            throw new \RuntimeException("{$method} {$url} failed: " . curl_error($ch));
        }
        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $headers, $body];
    }
}
