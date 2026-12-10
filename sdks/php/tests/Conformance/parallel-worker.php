<?php

/**
 * One instance of a `parallel` step: construct an SDK from the job's configure args, run the step,
 * print `{"result": ...}` or `{"error": ..., "code": ...}` as JSON.
 *
 * Usage: php parallel-worker.php <job.json>
 */

declare(strict_types=1);

use Sponsorkit\SponsorkitError;
use Sponsorkit\Tests\Conformance\Runner;

require __DIR__ . '/../../vendor/autoload.php';

$job = json_decode((string) file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
try {
    $sk = Runner::constructSdk($job['config'], null, null);
    $result = Runner::runOn($sk, $job['action'], $job['args']);
    echo json_encode(['result' => $result]);
} catch (SponsorkitError $e) {
    echo json_encode(['error' => $e->getMessage(), 'code' => $e->errorCode()]);
} catch (\Throwable $e) {
    echo json_encode(['error' => get_class($e) . ': ' . $e->getMessage()]);
    exit(1);
}
