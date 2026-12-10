<?php

declare(strict_types=1);

namespace Sponsorkit\Tests\Conformance;

/**
 * Starts the conformance fake server (`bun sdks/conformance/server.ts`) once per test process and
 * talks to its control API.
 */
final class FakeServer
{
    public const KIT = __DIR__ . '/../../../conformance';

    private static ?self $instance = null;

    /** @var resource */
    private $process;
    /** @var array<int, resource> */
    private array $pipes;

    private function __construct(public readonly string $baseUrl)
    {
    }

    public static function get(): self
    {
        return self::$instance ??= self::start();
    }

    /** GET/POST/PATCH/DELETE a control endpoint; returns the decoded JSON. */
    public function call(string $method, string $path, mixed $body = null): mixed
    {
        [$status, , $text] = Http::request($method, $this->baseUrl . $path, $body === null ? null : json_encode($body, JSON_UNESCAPED_SLASHES));
        $data = json_decode($text);
        if ($status >= 400) {
            throw new \RuntimeException("{$method} {$path} -> {$status}: {$text}");
        }
        return $data;
    }

    public function state(): \stdClass
    {
        return $this->call('GET', '/__control');
    }

    /** @return list<\stdClass> */
    public function requests(int $since): array
    {
        return $this->call('GET', "/__control/requests?since={$since}")->requests;
    }

    private static function start(): self
    {
        $bun = self::findBun();
        if ($bun === null) {
            throw new \RuntimeException('bun is required to run the conformance fake server (https://bun.sh)');
        }
        $env = getenv();
        $env['SPONSORKIT_CONFORMANCE_EXIT_ON_STDIN_EOF'] = '1';
        $process = proc_open(
            [$bun, realpath(self::KIT . '/server.ts'), '--port', '0'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR],
            $pipes,
            null,
            $env,
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('Could not start the conformance fake server');
        }
        $line = (string) fgets($pipes[1]);
        if (preg_match('/^LISTENING (\d+)\n$/', $line, $m) !== 1) {
            proc_terminate($process);
            throw new \RuntimeException("Unexpected output from the conformance server: " . json_encode($line));
        }
        $server = new self("http://127.0.0.1:{$m[1]}");
        $server->process = $process;
        $server->pipes = $pipes;
        register_shutdown_function(static function () use ($server): void {
            @fclose($server->pipes[0]); // EOF on stdin stops the server
            @proc_terminate($server->process);
        });
        return $server;
    }

    private static function findBun(): ?string
    {
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            if ($dir !== '' && is_executable("{$dir}/bun")) {
                return "{$dir}/bun";
            }
        }
        $home = getenv('HOME');
        if (is_string($home) && is_executable("{$home}/.bun/bin/bun")) {
            return "{$home}/.bun/bin/bun";
        }
        return null;
    }
}
