<?php

/**
 * The harness's "browser": GET the URL and follow redirects, like a browser without JavaScript.
 * Runs as its own process so the SDK's loopback receiver can serve the callback meanwhile.
 *
 * Usage: php browser.php <url>
 */

declare(strict_types=1);

require __DIR__ . '/Http.php';

try {
    Sponsorkit\Tests\Conformance\Http::request('GET', $argv[1], null, true);
} catch (\Throwable $e) {
    fwrite(STDERR, "browser: {$e->getMessage()}\n");
    exit(1);
}
