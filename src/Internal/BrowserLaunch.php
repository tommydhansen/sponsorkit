<?php

declare(strict_types=1);

namespace Sponsorkit\Internal;

/**
 * Opening the browser, observed without blocking (PROTOCOL §7.0 "Browser launch"): the loopback
 * receiver keeps serving while a system launcher runs. A launcher that exits 0, or is still
 * running after {@see GRACE} seconds, counts as opened; one that exits non-zero has failed.
 *
 * @internal
 */
final class BrowserLaunch
{
    /** Seconds after which a still-running launcher counts as having opened the browser. */
    public const GRACE = 1.5;

    /** @var resource|null */
    private $process = null;
    private float $startedAt;

    private function __construct(private ?bool $result)
    {
        $this->startedAt = Util::monotonic();
    }

    /** An opener that already finished (a caller-supplied hook). */
    public static function finished(bool $opened): self
    {
        return new self($opened);
    }

    /** Start the system browser for `$url` (no shell: the URL is a single argv entry). */
    public static function system(string $url): self
    {
        if (!str_starts_with($url, 'https://') && !str_starts_with($url, 'http://')) {
            return new self(false);
        }
        $argv = self::launcherArgv($url);
        if ($argv === null || !function_exists('proc_open')) {
            return new self(false);
        }
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = @proc_open($argv, [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes);
        if (!is_resource($process)) {
            return new self(false);
        }
        $launch = new self(null);
        $launch->process = $process;
        return $launch;
    }

    /** True when opened, false when it failed, null while still undecided. */
    public function poll(): ?bool
    {
        if ($this->result !== null || $this->process === null) {
            return $this->result;
        }
        $status = proc_get_status($this->process);
        if (!$status['running']) {
            $this->result = $status['exitcode'] === 0;
            proc_close($this->process);
            $this->process = null;
        } elseif (Util::monotonic() - $this->startedAt >= self::GRACE) {
            $this->result = true; // still running: assume the browser is opening
        }
        return $this->result;
    }

    /** Block until it is decided (at most {@see GRACE} seconds); true when opened. */
    public function wait(): bool
    {
        while (($result = $this->poll()) === null) {
            usleep(20_000);
        }
        return $result;
    }

    /** @return list<string>|null */
    private static function launcherArgv(string $url): ?array
    {
        $browser = getenv('BROWSER');
        if (is_string($browser) && trim($browser) !== '') {
            // $BROWSER may list several commands separated by the path separator; use the first.
            $first = trim(explode(PATH_SEPARATOR, $browser)[0]);
            if ($first !== '') {
                return [$first, $url];
            }
        }
        if (PHP_OS_FAMILY === 'Darwin') {
            return ['open', $url];
        }
        if (PHP_OS_FAMILY === 'Windows') {
            return ['rundll32', 'url.dll,FileProtocolHandler', $url];
        }
        $opener = self::which('xdg-open');
        return $opener !== null ? [$opener, $url] : null;
    }

    private static function which(string $name): ?string
    {
        $path = getenv('PATH');
        foreach (explode(PATH_SEPARATOR, is_string($path) ? $path : '') as $dir) {
            if ($dir !== '' && is_file("{$dir}/{$name}") && is_executable("{$dir}/{$name}")) {
                return "{$dir}/{$name}";
            }
        }
        return null;
    }
}
