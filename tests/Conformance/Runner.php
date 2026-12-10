<?php

declare(strict_types=1);

namespace Sponsorkit\Tests\Conformance;

use Sponsorkit\CancellationToken;
use Sponsorkit\ContributionResult;
use Sponsorkit\Server;
use Sponsorkit\Sponsorkit;
use Sponsorkit\SponsorkitError;

/**
 * PHP port of sdks/conformance/src/runner.ts: runs one scenarios.json scenario against the SDK.
 *
 * Scenario data stays decoded as objects ({@see \stdClass}); SDK arguments are converted to arrays.
 */
final class Runner
{
    /** Defaults of the configure step (scenarios.schema.json). */
    private const CONFIGURE_DEFAULTS = ['apiBaseUrl' => '$BASE_URL', 'storageDir' => '$STORAGE_DIR', 'env' => []];

    /** @var array<string, string> */
    private array $static = [];
    /** @var array<string, string> */
    private array $constants = [];
    /** @var list<string> */
    private array $minted = [];
    /** @var array<string, string|false> */
    private array $savedEnv = [];
    /** @var array<string, mixed>|null */
    private ?array $config = null;
    private ?Sponsorkit $instance = null;
    /** @var list<resource> Running "browser" processes. */
    private array $browsers = [];

    private function __construct(private readonly FakeServer $server)
    {
    }

    public static function load(): \stdClass
    {
        return json_decode((string) file_get_contents(FakeServer::KIT . '/scenarios.json'), false, 512, JSON_THROW_ON_ERROR);
    }

    /** Run one scenario; throws {@see \AssertionError} listing every mismatch. */
    public static function run(\stdClass $scenario, \stdClass $variables, string $storageRoot): void
    {
        $runner = new self(FakeServer::get());
        $runner->execute($scenario, $variables, $storageRoot);
    }

    private function execute(\stdClass $scenario, \stdClass $variables, string $storageRoot): void
    {
        $control = $this->server;
        $storageDir = $storageRoot . '/' . $scenario->id . '-' . bin2hex(random_bytes(4));
        $control->call('POST', '/__control/reset');
        $control->call('POST', '/__control', ['scenario' => $scenario->id]);
        Sponsorkit::resetProcessState();
        $unreachable = $control->call('GET', '/__control/unreachable')->baseUrl;
        $initial = $control->state();
        $startSeq = $initial->lastRequestSeq;
        $this->static = [
            '$BASE_URL' => $this->server->baseUrl,
            '$SITE_BASE_URL' => $initial->siteBaseUrl,
            '$STORAGE_DIR' => $storageDir,
            '$UNREACHABLE_BASE_URL' => $unreachable,
        ];
        foreach (get_object_vars($variables) as $k => $v) {
            if (!str_starts_with($v, 'runtime:')) {
                $this->constants[$k] = $v;
            }
        }
        try {
            $this->runSteps($scenario);
        } finally {
            $this->reapBrowsers();
            $this->restoreEnv();
        }
        $this->checkFinal($scenario, $startSeq);
    }

    private function resolve(mixed $value): mixed
    {
        $value = Matcher::substitute(Matcher::substitute($value, $this->constants), $this->constants);
        return Matcher::substitute($value, $this->runtimeVars());
    }

    /** @return array<string, string> */
    private function runtimeVars(): array
    {
        $s = $this->server->state();
        $v = $this->static;
        $v['$NOW'] = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z');
        if (!empty($s->lastSessionToken)) {
            $v['$LAST_SESSION_TOKEN'] = $s->lastSessionToken;
        }
        foreach ($s->issuedSessionTokens ?? [] as $i => $t) {
            $v['$SESSION_TOKEN_' . ($i + 1)] = $t;
        }
        if ($this->minted !== []) {
            $v['$MINTED_SESSION_TOKEN'] = $this->minted[count($this->minted) - 1];
        }
        return $v;
    }

    private function runSteps(\stdClass $scenario): void
    {
        foreach ($scenario->steps as $index => $raw) {
            $label = 'step ' . ($index + 1) . " ({$raw->action})";
            $seq = $this->server->state()->lastRequestSeq;
            $started = hrtime(true);
            $returned = null;
            $thrown = null;
            $unrepresentable = false;
            try {
                if ($raw->action === 'group') {
                    foreach ($raw->steps as $s) {
                        $returned = $this->execStep($s->action, $s->action === 'configure' ? ($s->args ?? new \stdClass()) : $this->resolve($s->args ?? new \stdClass()));
                    }
                } elseif ($raw->action === 'parallel') {
                    $inner = $raw->args->step;
                    $returned = $this->parallel((int) $raw->args->instances, $inner->action, $this->resolve($inner->args ?? new \stdClass()));
                } else {
                    $returned = $this->execStep($raw->action, $raw->action === 'configure' ? ($raw->args ?? new \stdClass()) : $this->resolve($raw->args ?? new \stdClass()));
                }
            } catch (\TypeError $e) {
                // README §3.3: a value the SDK's types cannot represent counts as passed.
                if ($raw->action !== 'checkoutUrl') {
                    $thrown = $e;
                }
                $unrepresentable = true;
            } catch (\Throwable $e) {
                $thrown = $e;
            }
            $this->reapBrowsers();
            $seconds = (hrtime(true) - $started) / 1e9;
            if ($unrepresentable && $thrown === null) {
                continue;
            }
            $expect = $raw->expect ?? null;
            $problems = [];
            $code = $thrown instanceof SponsorkitError ? $thrown->errorCode() : null;
            if ($thrown !== null) {
                $what = $code ?? get_class($thrown) . ': ' . $thrown->getMessage();
                if ($expect === null || !isset($expect->throws)) {
                    $problems[] = "unexpected error: {$what}";
                } elseif ($code !== $expect->throws) {
                    $problems[] = "expected error {$expect->throws}, got {$what}";
                }
            } elseif ($expect !== null && isset($expect->throws)) {
                $problems[] = "expected error {$expect->throws}, but the step succeeded";
            }
            if ($expect !== null) {
                $ex = $this->resolve($expect);
                $value = self::normalize($returned);
                if ($thrown === null && property_exists($ex, 'returns')) {
                    $problems = [...$problems, ...Matcher::match($value, $ex->returns, 'returns')];
                }
                if ($thrown !== null && property_exists($ex, 'error')) {
                    $err = (object) [
                        'code' => $code,
                        'retryAfter' => $thrown instanceof SponsorkitError ? $thrown->retryAfter : null,
                    ];
                    $problems = [...$problems, ...Matcher::match($err, $ex->error, 'error')];
                }
                if ($thrown === null && property_exists($ex, 'contributionIds')) {
                    $items = $value->contributions ?? (isset($value->contribution) ? [$value->contribution] : []);
                    $got = array_map(static fn (\stdClass $c): string => $c->id, $items);
                    $want = $ex->contributionIds;
                    sort($got);
                    sort($want);
                    if ($got !== $want) {
                        $problems[] = 'contribution ids ' . json_encode($got) . ' != ' . json_encode($want);
                    }
                }
                if (property_exists($ex, 'requests')) {
                    $problems = [...$problems, ...Matcher::matchRequests($this->server->requests($seq), $ex->requests)];
                }
                if (isset($ex->minSeconds) && $seconds < $ex->minSeconds) {
                    $problems[] = sprintf('took %.2f s, expected >= %s', $seconds, $ex->minSeconds);
                }
                if (isset($ex->maxSeconds) && $seconds > $ex->maxSeconds) {
                    $problems[] = sprintf('took %.2f s, expected <= %s', $seconds, $ex->maxSeconds);
                }
            }
            if ($problems !== []) {
                throw new \AssertionError("{$scenario->id} / {$label}:\n  - " . implode("\n  - ", $problems));
            }
        }
    }

    private function execStep(string $action, mixed $args): mixed
    {
        switch ($action) {
            case 'configure':
                $this->instance = null;
                $config = self::toArray($this->resolve($args));
                $this->config = $config + self::toArray($this->resolve((object) self::CONFIGURE_DEFAULTS));
                $this->setProcessEnv($this->config['processEnv'] ?? []);
                $this->instance = $this->construct($this->config);
                return null;
            case 'restart':
                if ($this->config === null) {
                    throw new \AssertionError('restart before configure');
                }
                $this->instance = null;
                Sponsorkit::resetProcessState();
                $this->instance = $this->construct($this->config);
                return null;
            case 'verifySession':
                $a = self::toArray($args);
                return Server::verifySession($a['token'], $a['targets'], $a['apiBaseUrl'] ?? $this->server->baseUrl);
            case 'control':
                return $this->server->call('PATCH', '/__control', $args);
            case 'mintSession':
                $r = $this->server->call('POST', '/__control/sessions', $args);
                $this->minted[] = $r->sessionToken;
                return $r;
            case 'writeStorage':
                $path = $this->resolve($args->path ?? '$STORAGE_FILE');
                if (!is_dir(dirname($path))) {
                    mkdir(dirname($path), 0700, true);
                }
                file_put_contents($path, json_encode($args->json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                chmod($path, 0600);
                return null;
            case 'wait':
                usleep((int) ($args->seconds * 1e6));
                return null;
        }
        if ($this->instance === null) {
            throw new \AssertionError('No SDK instance (configure failed or was not called)');
        }
        return self::runOn($this->instance, $action, self::toArray($args));
    }

    /**
     * Run an SDK action on an instance (also used by parallel-worker.php).
     *
     * @param array<string, mixed> $a
     */
    public static function runOn(Sponsorkit $sk, string $action, array $a): mixed
    {
        $cancel = isset($a['cancelAfter']) ? CancellationToken::afterSeconds((float) $a['cancelAfter']) : null;
        return match ($action) {
            'signIn' => $sk->signIn(provider: $a['provider'] ?? null, method: $a['method'], cancel: $cancel),
            'isSignedIn' => $sk->isSignedIn(),
            'getFinancialContribution' => $sk->getFinancialContribution($a['cacheTtl'] ?? null),
            'openCheckout' => $sk->openCheckout(
                provider: $a['provider'] ?? null,
                amount: $a['amount'] ?? null,
                currency: $a['currency'] ?? null,
                frequency: $a['frequency'] ?? null,
                timeout: $a['timeout'] ?? Sponsorkit::CHECKOUT_TIMEOUT,
                cancel: $cancel,
                method: $a['method'] ?? null,
                pollInterval: $a['pollInterval'] ?? null,
            ),
            'checkoutUrl' => $sk->checkoutUrl(
                provider: $a['provider'] ?? null,
                amount: $a['amount'] ?? null,
                currency: $a['currency'] ?? null,
                frequency: $a['frequency'] ?? null,
            ),
            'signOut' => $sk->signOut(),
            'nagDue' => $sk->nag($a['id'], every: $a['every'], orEvery: $a['orEvery'] ?? null)->due(
                match ($a['predicate']) {
                    'always' => static fn (ContributionResult $fc): bool => true,
                    'never' => static fn (ContributionResult $fc): bool => false,
                    'noActive' => static fn (ContributionResult $fc): bool => $fc->active() === [],
                },
                $a['force'] ?? false,
            ),
            'nagShown' => $sk->nag($a['id'])->shown(),
            default => throw new \AssertionError("unknown SDK action {$action}"),
        };
    }

    /**
     * Construct an SDK instance from configure args.
     *
     * @param array<string, mixed> $config
     * @param (callable(string): mixed)|null $openBrowser
     */
    public static function constructSdk(array $config, ?callable $openBrowser, ?callable $promptForCode): Sponsorkit
    {
        $optional = [];
        foreach (['devChecks', 'signInTimeout', 'requestTimeout', 'interactive', 'siteBaseUrl'] as $k) {
            // siteBaseUrl is passed whenever present, "" included (the SDK treats "" as unset).
            if (array_key_exists($k, $config)) {
                $optional[$k] = $config[$k];
            }
        }
        return new Sponsorkit(...[
            'github' => $config['github'] ?? null,
            'openCollective' => $config['openCollective'] ?? null,
            'appName' => $config['appName'] ?? null,
            'cacheTtl' => $config['cacheTtl'] ?? 3600,
            'mock' => $config['mock'] ?? null,
            'storageDir' => $config['storageDir'],
            'apiBaseUrl' => $config['apiBaseUrl'],
            'openBrowser' => $openBrowser,
            'promptForCode' => $promptForCode,
            'signInMethod' => $config['signInMethod'] ?? 'auto',
            'env' => array_map('strval', $config['env']),
        ] + $optional);
    }

    /** @param array<string, mixed> $config */
    private function construct(array $config): Sponsorkit
    {
        return self::constructSdk($config, $this->openBrowser(...), self::promptForCode(...));
    }

    /** The harness's openBrowser: a background process that GETs the URL and follows redirects. */
    private function openBrowser(string $url): bool
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/browser.php', $url],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => STDERR],
            $pipes,
        );
        if (!is_resource($process)) {
            return false;
        }
        $this->browsers[] = $process;
        return true;
    }

    /** The harness's promptForCode: GET the paste URL and return the code it shows. */
    private static function promptForCode(string $url): string
    {
        [$status, $headers] = Http::request('GET', $url, null, true);
        $code = $headers['sponsorkit-conformance-code'] ?? '';
        if ($code === '') {
            throw new \RuntimeException("No code at {$url} (status {$status})");
        }
        return $code;
    }

    /** Wait for the "browser" processes this step started (they finish quickly). */
    private function reapBrowsers(): void
    {
        $deadline = microtime(true) + 15;
        foreach ($this->browsers as $p) {
            while (proc_get_status($p)['running'] && microtime(true) < $deadline) {
                usleep(10_000);
            }
            if (proc_get_status($p)['running']) {
                proc_terminate($p);
            }
            proc_close($p);
        }
        $this->browsers = [];
    }

    /**
     * Construct `$n` new instances from the last configure args, each in its own PHP process, and
     * run the step on all of them concurrently (PHP's unit of concurrency is the process).
     *
     * @return list<mixed>
     */
    private function parallel(int $n, string $action, mixed $args): array
    {
        if ($this->config === null) {
            throw new \AssertionError('parallel before configure');
        }
        $job = tempnam(sys_get_temp_dir(), 'skjob');
        file_put_contents($job, json_encode(['config' => $this->config, 'action' => $action, 'args' => self::toArray($args)]));
        $procs = [];
        $outs = [];
        for ($i = 0; $i < $n; $i++) {
            $procs[] = proc_open([PHP_BINARY, __DIR__ . '/parallel-worker.php', $job], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes)
                ?: throw new \RuntimeException('Could not start a parallel worker');
            $outs[] = $pipes[1];
        }
        $results = [];
        foreach ($procs as $i => $p) {
            $out = stream_get_contents($outs[$i]);
            fclose($outs[$i]);
            $exit = proc_close($p);
            $decoded = json_decode((string) $out);
            if ($exit !== 0 || !$decoded instanceof \stdClass || isset($decoded->error)) {
                @unlink($job);
                $code = $decoded->error ?? 'worker failed';
                if (is_string($decoded->code ?? null)) {
                    throw new SponsorkitError($decoded->code, (string) $code);
                }
                throw new \RuntimeException("parallel worker {$i}: {$code} (exit {$exit})");
            }
            $results[] = $decoded->result ?? null;
        }
        @unlink($job);
        return $results;
    }

    /** @param array<string, string>|mixed $values */
    private function setProcessEnv(mixed $values): void
    {
        foreach ((array) $values as $k => $v) {
            if (!array_key_exists($k, $this->savedEnv)) {
                $this->savedEnv[$k] = getenv($k);
            }
            putenv("{$k}={$v}");
        }
    }

    private function restoreEnv(): void
    {
        foreach ($this->savedEnv as $k => $v) {
            putenv($v === false ? $k : "{$k}={$v}");
        }
        $this->savedEnv = [];
    }

    private function checkFinal(\stdClass $scenario, int $startSeq): void
    {
        if (!isset($scenario->expect)) {
            return;
        }
        $fin = $this->resolve($scenario->expect);
        $problems = [];
        if (isset($fin->requests)) {
            $problems = [...$problems, ...Matcher::matchRequests($this->server->requests($startSeq), $fin->requests)];
        }
        foreach ($fin->files ?? [] as $f) {
            if (isset($f->glob)) {
                $dir = dirname($f->glob);
                $pattern = basename($f->glob);
                $n = is_dir($dir) ? count(array_filter(scandir($dir) ?: [], static fn (string $x): bool => fnmatch($pattern, $x))) : 0;
                if ($n !== $f->count) {
                    $problems[] = "{$f->glob}: {$n} file(s), expected {$f->count}";
                }
                continue;
            }
            $path = $f->path;
            clearstatcache(true, $path);
            $exists = file_exists($path);
            if ($f->exists === true && !$exists) {
                $problems[] = "{$path}: does not exist";
            }
            if ($f->exists === false && $exists) {
                $problems[] = "{$path}: exists but should not";
            }
            if (!$exists) {
                continue;
            }
            if (($f->kind ?? null) === 'directory' && !is_dir($path)) {
                $problems[] = "{$path}: not a directory";
            }
            if (($f->kind ?? null) === 'file' && !is_file($path)) {
                $problems[] = "{$path}: not a file";
            }
            if (isset($f->mode) && PHP_OS_FAMILY !== 'Windows') {
                $mode = sprintf('0%o', fileperms($path) & 0777);
                if ($mode !== $f->mode) {
                    $problems[] = "{$path}: mode {$mode}, expected {$f->mode}";
                }
            }
            if (isset($f->json) || isset($f->schema)) {
                try {
                    $data = json_decode((string) file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException $e) {
                    $problems[] = "{$path}: not valid JSON ({$e->getMessage()})";
                    continue;
                }
                if (($f->schema ?? null) === 'storage-file') {
                    $schema = json_decode((string) file_get_contents(FakeServer::KIT . '/schemas/storage-file.schema.json'));
                    foreach (SchemaValidator::validate($data, $schema) as $err) {
                        $problems[] = "{$path}: does not match the storage-file schema: {$err}";
                    }
                }
                if (isset($f->json)) {
                    $problems = [...$problems, ...Matcher::match($data, $f->json, basename($path))];
                }
            }
        }
        if ($problems !== []) {
            throw new \AssertionError("{$scenario->id} / final expectations:\n  - " . implode("\n  - ", $problems));
        }
    }

    /** A returned value as JSON objects, like the other harnesses compare it. */
    private static function normalize(mixed $value): mixed
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }
        return json_decode((string) json_encode($value), false);
    }

    /** @return array<string, mixed> */
    private static function toArray(mixed $value): array
    {
        return (array) json_decode((string) json_encode($value), true);
    }
}
