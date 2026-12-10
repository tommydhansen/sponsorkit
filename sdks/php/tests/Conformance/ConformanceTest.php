<?php

declare(strict_types=1);

namespace Sponsorkit\Tests\Conformance;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sponsorkit\Sponsorkit;

/**
 * Data-driven conformance suite: one test per scenario in sdks/conformance/scenarios.json, run
 * against the fake server (`bun sdks/conformance/server.ts`, started once per test process).
 */
final class ConformanceTest extends TestCase
{
    private static ?string $storageRoot = null;

    /** @return iterable<string, array{\stdClass, \stdClass}> */
    public static function scenarios(): iterable
    {
        $file = Runner::load();
        foreach ($file->scenarios as $scenario) {
            yield $scenario->id => [$scenario, $file->variables];
        }
    }

    public static function setUpBeforeClass(): void
    {
        self::$storageRoot = sys_get_temp_dir() . '/sponsorkit-php-conformance-' . bin2hex(random_bytes(4));
        mkdir(self::$storageRoot, 0700, true);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$storageRoot !== null) {
            self::removeTree(self::$storageRoot);
        }
    }

    protected function tearDown(): void
    {
        Sponsorkit::resetProcessState();
    }

    public function testScenarioIdsAreUnique(): void
    {
        $ids = array_map(static fn (\stdClass $s): string => $s->id, Runner::load()->scenarios);
        self::assertSame(count($ids), count(array_unique($ids)));
    }

    #[DataProvider('scenarios')]
    public function testScenario(\stdClass $scenario, \stdClass $variables): void
    {
        Runner::run($scenario, $variables, (string) self::$storageRoot);
        $this->addToAssertionCount(1);
    }

    private static function removeTree(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = "{$dir}/{$entry}";
            if (is_dir($path) && !is_link($path)) {
                @chmod($path, 0700);
                self::removeTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
