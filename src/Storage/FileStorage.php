<?php

declare(strict_types=1);

namespace Sponsorkit\Storage;

/**
 * Stores `<key>.json` files in a directory (the default storage, PROTOCOL §8).
 *
 * The directory is created with mode `0700` on the first write; files are written `0600` through a
 * temporary `<file>.<random>.tmp` that is renamed over the target file, so readers never see a
 * partial file.
 */
final class FileStorage implements Storage
{
    public function __construct(
        /** The storage directory. */
        public readonly string $directory,
    ) {
    }

    /**
     * The per-user config directory used when no `storageDir` is given (SPEC §7.6):
     *
     * - Linux and other POSIX: `$XDG_CONFIG_HOME/sponsorkit` (default `$HOME/.config/sponsorkit`)
     * - macOS: `$HOME/Library/Application Support/sponsorkit`
     * - Windows: `%APPDATA%\sponsorkit` (default `%USERPROFILE%\AppData\Roaming\sponsorkit`)
     *
     * Returns null when none can be determined (for example `HOME` is unset or relative). The client
     * then keeps its state in memory; it never falls back to the current working directory.
     *
     * @param array<string, string>|null $env Defaults to the process environment.
     */
    public static function defaultDirectory(?array $env = null): ?string
    {
        $get = static function (string $name) use ($env): ?string {
            $v = $env === null ? getenv($name) : ($env[$name] ?? null);
            return is_string($v) && $v !== '' ? $v : null;
        };
        if (PHP_OS_FAMILY === 'Windows') {
            $appdata = self::absolute($get('APPDATA'));
            if ($appdata !== null) {
                return $appdata . '\\sponsorkit';
            }
            $profile = self::absolute($get('USERPROFILE'));
            return $profile !== null ? $profile . '\\AppData\\Roaming\\sponsorkit' : null;
        }
        $home = self::absolute($get('HOME'));
        if (PHP_OS_FAMILY === 'Darwin') {
            return $home !== null ? $home . '/Library/Application Support/sponsorkit' : null;
        }
        $xdg = self::absolute($get('XDG_CONFIG_HOME'));
        if ($xdg !== null) {
            return $xdg . '/sponsorkit';
        }
        return $home !== null ? $home . '/.config/sponsorkit' : null;
    }

    /** The file that holds `$key`. */
    public function path(string $key): string
    {
        return rtrim($this->directory, '/\\') . DIRECTORY_SEPARATOR . $key . '.json';
    }

    public function read(string $key): ?string
    {
        $path = $this->path($key);
        if (!is_file($path)) {
            return null;
        }
        $text = @file_get_contents($path);
        if ($text === false) {
            if (!file_exists($path)) {
                return null; // deleted between the check and the read
            }
            throw new \RuntimeException("Could not read {$path}");
        }
        return $text;
    }

    public function write(string $key, string $data): void
    {
        $this->ensureDirectory();
        $target = $this->path($key);
        $tmp = $target . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $fh = @fopen($tmp, 'xb');
        if ($fh === false) {
            throw new \RuntimeException("Could not create {$tmp}: " . (error_get_last()['message'] ?? 'unknown error'));
        }
        try {
            @chmod($tmp, 0600);
            $ok = @fwrite($fh, $data) === strlen($data) && @fflush($fh);
            if ($ok && function_exists('fsync')) {
                $ok = @fsync($fh);
            }
            @fclose($fh);
            $fh = null;
            if (!$ok || !@rename($tmp, $target)) {
                throw new \RuntimeException("Could not write {$target}: " . (error_get_last()['message'] ?? 'unknown error'));
            }
        } catch (\Throwable $e) {
            if (is_resource($fh)) {
                @fclose($fh);
            }
            @unlink($tmp);
            throw $e;
        }
    }

    public function delete(string $key): void
    {
        $path = $this->path($key);
        if (file_exists($path) && !@unlink($path) && file_exists($path)) {
            throw new \RuntimeException("Could not delete {$path}");
        }
    }

    private function ensureDirectory(): void
    {
        if (is_dir($this->directory)) {
            return;
        }
        if (!@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new \RuntimeException("Could not create {$this->directory}: " . (error_get_last()['message'] ?? 'unknown error'));
        }
        @chmod($this->directory, 0700); // mkdir's mode is masked by the umask
    }

    private static function absolute(?string $path): ?string
    {
        if ($path === null) {
            return null;
        }
        $isAbsolute = PHP_OS_FAMILY === 'Windows'
            ? preg_match('/^(?:[A-Za-z]:[\\\\\/]|\\\\\\\\)/', $path) === 1
            : str_starts_with($path, '/');
        return $isAbsolute ? rtrim($path, '/\\') : null;
    }
}
