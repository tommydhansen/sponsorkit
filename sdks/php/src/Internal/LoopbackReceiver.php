<?php

declare(strict_types=1);

namespace Sponsorkit\Internal;

/**
 * The native loopback sign-in receiver (PROTOCOL §7, RFC 8252 §7.3).
 *
 * Listens on `127.0.0.1:<random>` for `GET /callback?code=…` or `?error=…`. PHP has no threads, so
 * the caller drives it with {@see pump()} while it waits. A callback with neither a non-empty `code`
 * nor a non-empty `error` gets `400` and is otherwise ignored (PROTOCOL §7.0).
 *
 * @internal
 */
final class LoopbackReceiver
{
    private const PAGE = '<!doctype html><html><head><meta charset="utf-8"><title>Sponsorkit</title>'
        . '<style>body{font-family:system-ui,sans-serif;margin:4rem auto;max-width:32rem;text-align:center}</style>'
        . '</head><body><h1>%s</h1><p>You can close this window.</p></body></html>';
    /** Seconds a connected client gets to send its request line and headers. */
    private const READ_TIMEOUT = 5.0;

    /** @var resource */
    private $server;
    private int $port;
    /** @var array{kind: 'code'|'error', value: string}|null */
    private ?array $outcome = null;

    /**
     * @param string|null $redirectAfterCode When set, a successful callback answers `302` to this URL
     *     (checkout continues in the same browser tab) instead of the "You can close this window" page.
     * @throws \RuntimeException when it cannot bind.
     */
    public function __construct(private readonly ?string $redirectAfterCode = null)
    {
        $errno = 0;
        $errstr = '';
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) {
            throw new \RuntimeException("Could not listen on 127.0.0.1: {$errstr}");
        }
        stream_set_blocking($server, false);
        $name = (string) stream_socket_get_name($server, false);
        $this->server = $server;
        $this->port = (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    public function __destruct()
    {
        $this->close();
    }

    /** `http://127.0.0.1:<port>/callback`. */
    public function redirectUri(): string
    {
        return "http://127.0.0.1:{$this->port}/callback";
    }

    /** @return array{kind: 'code'|'error', value: string}|null The callback received so far. */
    public function outcome(): ?array
    {
        return $this->outcome;
    }

    /** Serve requests for up to `$seconds`; returns early once a callback arrived. */
    public function pump(float $seconds): void
    {
        $deadline = Util::monotonic() + max(0.0, $seconds);
        while ($this->outcome === null && is_resource($this->server)) {
            $remaining = max(0.0, $deadline - Util::monotonic());
            $read = [$this->server];
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, (int) $remaining, (int) (fmod($remaining, 1.0) * 1e6));
            if ($ready === false || $ready === 0) {
                return; // timed out, or interrupted by a signal: let the caller re-check its state
            }
            $client = @stream_socket_accept($this->server, 0);
            if ($client !== false) {
                $this->handle($client);
            }
            if (Util::monotonic() >= $deadline) {
                return;
            }
        }
    }

    public function close(): void
    {
        if (is_resource($this->server)) {
            fclose($this->server);
        }
    }

    /** @param resource $client */
    private function handle($client): void
    {
        try {
            $head = $this->readHead($client);
            if ($head === null) {
                return;
            }
            $line = strtok($head, "\r\n");
            $parts = explode(' ', $line === false ? '' : $line);
            $method = $parts[0];
            $target = $parts[1] ?? '';
            $path = (string) parse_url($target, PHP_URL_PATH);
            if ($path !== '/callback') {
                $this->send($client, 404, 'text/plain; charset=utf-8', 'Not found');
                return;
            }
            if ($method !== 'GET') {
                $this->send($client, 405, 'text/plain; charset=utf-8', 'Method not allowed', ['Allow: GET']);
                return;
            }
            $query = [];
            parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
            $code = is_string($query['code'] ?? null) ? $query['code'] : '';
            $error = is_string($query['error'] ?? null) ? $query['error'] : '';
            if ($code === '' && $error === '') {
                // PROTOCOL §7.0: neither a code nor an error (a stray or prefetch request).
                $this->send($client, 400, 'text/plain; charset=utf-8', 'Missing code or error');
                return;
            }
            $this->outcome = $code !== '' ? ['kind' => 'code', 'value' => $code] : ['kind' => 'error', 'value' => $error];
            if ($code !== '' && $this->redirectAfterCode !== null) {
                $this->send($client, 302, null, '', ['Location: ' . $this->redirectAfterCode]);
                return;
            }
            $title = $code !== ''
                ? 'Signed in to Sponsorkit'
                : 'Sign-in failed (' . htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ')';
            $this->send($client, 200, 'text/html; charset=utf-8', sprintf(self::PAGE, $title));
        } finally {
            @fclose($client);
        }
    }

    /** @param resource $client */
    private function readHead($client): ?string
    {
        stream_set_blocking($client, false);
        $deadline = Util::monotonic() + self::READ_TIMEOUT;
        $head = '';
        while (!str_contains($head, "\r\n\r\n") && strlen($head) < 16384) {
            $remaining = $deadline - Util::monotonic();
            if ($remaining <= 0) {
                return null;
            }
            $read = [$client];
            $write = null;
            $except = null;
            if (@stream_select($read, $write, $except, (int) $remaining, (int) (fmod($remaining, 1.0) * 1e6)) < 1) {
                continue;
            }
            $chunk = @fread($client, 4096);
            if ($chunk === false || ($chunk === '' && feof($client))) {
                return $head === '' ? null : $head;
            }
            $head .= $chunk;
        }
        return $head;
    }

    /**
     * @param resource $client
     * @param list<string> $extra
     */
    private function send($client, int $status, ?string $contentType, string $body, array $extra = []): void
    {
        $reason = [200 => 'OK', 302 => 'Found', 400 => 'Bad Request', 404 => 'Not Found', 405 => 'Method Not Allowed'][$status] ?? '';
        $lines = ["HTTP/1.1 {$status} {$reason}"];
        if ($contentType !== null) {
            $lines[] = "Content-Type: {$contentType}";
        }
        array_push($lines, ...$extra);
        $lines[] = 'Content-Length: ' . strlen($body);
        $lines[] = 'Cache-Control: no-store';
        $lines[] = 'Connection: close';
        stream_set_blocking($client, true);
        stream_set_timeout($client, (int) self::READ_TIMEOUT);
        @fwrite($client, implode("\r\n", $lines) . "\r\n\r\n" . $body);
    }
}
