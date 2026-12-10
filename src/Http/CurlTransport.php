<?php

declare(strict_types=1);

namespace Sponsorkit\Http;

/** The default {@see HttpTransport}, built on ext-curl. Reuses one connection per instance. */
final class CurlTransport implements HttpTransport
{
    private ?\CurlHandle $handle = null;

    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): HttpResponse
    {
        if (!str_starts_with($url, 'http://') && !str_starts_with($url, 'https://')) {
            throw new TransportException("Unsupported URL {$url}");
        }
        $ch = $this->handle ??= curl_init();
        curl_reset($ch);
        $received = [];
        $lines = ['Expect:']; // no "100 Continue" round trip for POST bodies
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }
        $ms = $timeout > 0 ? max(1, (int) ceil($timeout * 1000)) : 0;
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_TIMEOUT_MS => $ms,
            CURLOPT_CONNECTTIMEOUT_MS => $ms,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_ENCODING => '',
            CURLOPT_HEADERFUNCTION => static function ($_, string $line) use (&$received): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $received = []; // a new response (e.g. after an informational one)
                } elseif (($colon = strpos($line, ':')) !== false) {
                    $received[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
                }
                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $text = curl_exec($ch);
        if (!is_string($text)) {
            $error = curl_error($ch);
            // Do not reuse a handle whose connection failed.
            $this->handle = null;
            throw new TransportException($error !== '' ? $error : 'HTTP request failed');
        }
        return new HttpResponse((int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $received, $text);
    }
}
