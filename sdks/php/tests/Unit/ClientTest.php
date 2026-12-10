<?php

declare(strict_types=1);

namespace Sponsorkit\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sponsorkit\CancellationToken;
use Sponsorkit\ContributionResult;
use Sponsorkit\Http\HttpResponse;
use Sponsorkit\Http\TransportException;
use Sponsorkit\Internal\StoredState;
use Sponsorkit\Server;
use Sponsorkit\Sponsorkit;
use Sponsorkit\SponsorkitError;
use Sponsorkit\Storage\FileStorage;
use Sponsorkit\Storage\MemoryStorage;

final class ClientTest extends TestCase
{
    private const TOKEN = 'sks_test-token';
    private string $dir;

    protected function setUp(): void
    {
        Sponsorkit::resetProcessState();
        $this->dir = sys_get_temp_dir() . '/sponsorkit-php-unit-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        Sponsorkit::resetProcessState();
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @chmod($this->dir, 0700);
        @rmdir($this->dir);
    }

    /** @param array<string, mixed> $options */
    private function sdk(FakeTransport $transport, array $options = []): Sponsorkit
    {
        return new Sponsorkit(...$options + [
            'github' => 'octocat',
            'storageDir' => $this->dir,
            'env' => [],
            'transport' => $transport,
            'interactive' => false,
        ]);
    }

    /** @return array<string, mixed> */
    private static function apiResult(array $contributions = [], array $extra = []): array
    {
        return $extra + [
            'signedIn' => true,
            'disabled' => false,
            'mock' => false,
            'targets' => ['github:octocat'],
            'supporter' => ['id' => 'sup_1', 'identities' => [['provider' => 'github', 'id' => '1', 'handle' => 'me', 'needsReconnect' => false]]],
            'contributions' => $contributions,
            'fetchedAt' => '2026-12-01T00:00:00Z',
            'stale' => false,
            'fromCache' => false,
        ];
    }

    /** @return array<string, mixed> */
    private static function contribution(string $id, string $provider = 'github', string $status = 'active'): array
    {
        return [
            'id' => $id,
            'provider' => $provider,
            'target' => $provider === 'github' ? 'github:octocat' : 'open-collective:oc',
            'sponsor' => ['type' => 'user', 'provider' => $provider, 'id' => '1', 'handle' => 'me'],
            'via' => 'direct',
            'kind' => 'recurring',
            'frequency' => 'monthly',
            'status' => $status,
            'amount' => ['value' => 500, 'currency' => 'USD'],
            'tier' => null,
            'flags' => [],
            'private' => false,
            'startedAt' => '2026-01-01T00:00:00Z',
            'endedAt' => null,
            'lastChargedAt' => null,
            'nextChargeAt' => null,
            'totalContributed' => null,
        ];
    }

    private function writeState(string $json, string $hash): void
    {
        (new FileStorage($this->dir))->write($hash, $json);
    }

    private function signedInFile(Sponsorkit $sk, ?array $cache = null, string $storedAt = '2026-12-01T00:00:00.000Z'): void
    {
        $doc = ['v' => 1, 'sessionToken' => self::TOKEN];
        if ($cache !== null) {
            $doc['cache'] = ['result' => $cache, 'storedAt' => $storedAt];
        }
        $this->writeState((string) json_encode($doc), $sk->targetsHash());
    }

    public function testSignedOutMakesNoRequest(): void
    {
        $t = new FakeTransport();
        $r = $this->sdk($t)->getFinancialContribution();
        self::assertFalse($r->signedIn);
        self::assertSame([], $t->requests);
    }

    public function testFetchesAndCachesThenServesFromCache(): void
    {
        $t = new FakeTransport([FakeTransport::json(200, self::apiResult([self::contribution('con_github_a')]))]);
        $sk = $this->sdk($t);
        $this->signedInFile($sk);
        $r = $sk->getFinancialContribution();
        self::assertFalse($r->fromCache);
        self::assertCount(1, $r->active());
        self::assertSame('Bearer ' . self::TOKEN, $t->requests[0]['headers']['Authorization']);
        self::assertStringStartsWith('sponsorkit-php/', $t->requests[0]['headers']['User-Agent']);
        $again = $sk->getFinancialContribution();
        self::assertTrue($again->fromCache);
        self::assertCount(1, $t->requests);
        self::assertSame(0600, fileperms($this->dir . '/' . $sk->targetsHash() . '.json') & 0777);
        self::assertSame(0700, fileperms($this->dir) & 0777);
    }

    public function testOfflineWithoutCacheReturnsSignedInStaleEmpty(): void
    {
        $t = new FakeTransport([new TransportException('refused')]);
        $sk = $this->sdk($t);
        $this->signedInFile($sk);
        $r = $sk->getFinancialContribution();
        self::assertTrue($r->signedIn);
        self::assertTrue($r->stale);
        self::assertNull($r->supporter);
        self::assertTrue($sk->isSignedIn());
    }

    public function testServerErrorServesStaleCache(): void
    {
        $t = new FakeTransport([FakeTransport::json(503, ['code' => 'internal'])]);
        $sk = $this->sdk($t);
        $this->signedInFile($sk, self::apiResult([self::contribution('con_github_a')]));
        $r = $sk->getFinancialContribution(0);
        self::assertTrue($r->fromCache);
        self::assertTrue($r->stale);
        self::assertCount(1, $r->contributions);
    }

    public function testRateLimitIsHonouredWithoutAnotherRequest(): void
    {
        $t = new FakeTransport([FakeTransport::json(429, ['code' => 'rate_limited'], ['Retry-After' => '120'])]);
        $sk = $this->sdk($t);
        $this->signedInFile($sk, self::apiResult());
        $sk->getFinancialContribution(0);
        $r = $sk->getFinancialContribution(0);
        self::assertTrue($r->stale);
        self::assertCount(1, $t->requests);
    }

    public function testSessionInvalidSignsOut(): void
    {
        $t = new FakeTransport([FakeTransport::json(401, ['code' => 'session_invalid'])]);
        $sk = $this->sdk($t);
        $this->signedInFile($sk, self::apiResult());
        self::assertFalse($sk->getFinancialContribution(0)->signedIn);
        self::assertFalse($sk->isSignedIn());
    }

    public function testRenewedSessionReplacesTheToken(): void
    {
        $t = new FakeTransport([FakeTransport::json(200, self::apiResult(), ['Sponsorkit-Session' => 'sks_renewed'])]);
        $sk = $this->sdk($t);
        $this->signedInFile($sk);
        $sk->getFinancialContribution(0);
        $state = StoredState::parse((string) file_get_contents($this->dir . '/' . $sk->targetsHash() . '.json'));
        self::assertSame('sks_renewed', $state->sessionToken);
    }

    public function testPartialOutageMergesCachedContributions(): void
    {
        $t = new FakeTransport([FakeTransport::json(200, self::apiResult([self::contribution('con_github_a')], ['stale' => true, 'unavailable' => ['open-collective']]))]);
        $sk = $this->sdk($t, ['openCollective' => 'oc']);
        $this->signedInFile($sk, self::apiResult([self::contribution('con_oc_b', 'open-collective'), self::contribution('con_github_old')]));
        $r = $sk->getFinancialContribution(0);
        self::assertTrue($r->stale);
        self::assertFalse($r->fromCache);
        self::assertSame(['con_github_a', 'con_oc_b'], array_map(static fn ($c) => $c->id, $r->contributions));
    }

    public function testMalformedStorageCountsAsAbsent(): void
    {
        $t = new FakeTransport();
        $sk = $this->sdk($t);
        foreach (['', 'not json', '[]', '{"v":2,"sessionToken":"sks_x"}', '{"v":1,"sessionToken":"nope"}', "{\"v\":1,\"sessionToken\":\"sks_\xff\"}", '{"v":1,"sessionToken":null,"nags":null,"cache":{"result":null,"storedAt":"bad"}}'] as $doc) {
            $this->writeState($doc, $sk->targetsHash());
            self::assertFalse($sk->isSignedIn(), $doc);
            self::assertFalse($sk->getFinancialContribution()->signedIn);
        }
        self::assertSame([], $t->requests);
    }

    public function testFractionalTimestampsOfAnyLengthAreAccepted(): void
    {
        $t = new FakeTransport();
        $sk = $this->sdk($t, ['clock' => static fn () => new \DateTimeImmutable('2026-12-01T00:00:10Z')]);
        foreach (['2026-12-01T00:00:00.1234567Z', '2026-12-01T00:00:00Z', '2026-12-01T01:00:00.5+01:00'] as $at) {
            $this->signedInFile($sk, self::apiResult(), $at);
            self::assertTrue($sk->getFinancialContribution()->fromCache, $at);
        }
    }

    public function testSignOutKeepsNagState(): void
    {
        $sk = $this->sdk(new FakeTransport(), ['interactive' => true]);
        $this->writeState((string) json_encode(['v' => 1, 'sessionToken' => self::TOKEN, 'nags' => ['n' => ['runs' => 3, 'lastShown' => null]]]), $sk->targetsHash());
        $sk->signOut();
        $state = StoredState::parse((string) file_get_contents($this->dir . '/' . $sk->targetsHash() . '.json'));
        self::assertNull($state->sessionToken);
        self::assertSame(3, $state->nags['n']['runs']);
    }

    public function testSignOutFailureIsInvalidConfig(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            self::markTestSkipped('root ignores directory permissions');
        }
        $sk = $this->sdk(new FakeTransport());
        $this->signedInFile($sk);
        chmod($this->dir, 0500);
        try {
            $sk->signOut();
            self::fail('signOut succeeded on a read-only directory');
        } catch (SponsorkitError $e) {
            self::assertSame(SponsorkitError::INVALID_CONFIG, $e->errorCode());
        } finally {
            chmod($this->dir, 0700);
        }
    }

    public function testPasteSignInExchangesTheCode(): void
    {
        $t = new FakeTransport([FakeTransport::json(200, ['sessionToken' => self::TOKEN, 'expiresAt' => '2027-06-01T00:00:00Z', 'result' => self::apiResult()])]);
        $seen = null;
        $sk = $this->sdk($t, ['promptForCode' => static function (string $url) use (&$seen): string {
            $seen = $url;
            return " skc_code \n";
        }, 'appName' => 'my-cli']);
        ob_start();
        $r = $sk->signIn(method: 'paste');
        ob_end_clean();
        self::assertTrue($r->signedIn);
        self::assertTrue($sk->isSignedIn());
        self::assertStringStartsWith('https://ffmathy.github.io/sponsorkit/connect/?', (string) $seen);
        parse_str((string) parse_url((string) $seen, PHP_URL_QUERY), $q);
        self::assertSame('paste', $q['delivery']);
        self::assertSame('my-cli', $q['app_name']);
        $body = json_decode((string) $t->requests[0]['body'], true);
        self::assertSame('skc_code', $body['code']);
        self::assertSame($q['challenge'], rtrim(strtr(base64_encode(hash('sha256', $body['codeVerifier'], true)), '+/', '-_'), '='));
    }

    public function testUnexpected400FromTokenIsNetworkError(): void
    {
        $t = new FakeTransport([FakeTransport::json(400, ['code' => 'invalid_request'])]);
        $sk = $this->sdk($t, ['promptForCode' => static fn (): string => 'skc_x']);
        try {
            $sk->signIn(method: 'paste');
            self::fail('no error');
        } catch (SponsorkitError $e) {
            self::assertSame(SponsorkitError::NETWORK_ERROR, $e->errorCode());
        }
    }

    public function testCancelledBeforePromptThrowsCancelled(): void
    {
        $token = new CancellationToken();
        $token->cancel();
        $sk = $this->sdk(new FakeTransport(), ['promptForCode' => static fn (): string => 'skc_x']);
        self::assertThrowsCode(SponsorkitError::CANCELLED, static fn () => $sk->signIn(method: 'paste', cancel: $token));
    }

    public function testLoopbackTimeoutWhenTheBrowserNeverCallsBack(): void
    {
        $sk = $this->sdk(new FakeTransport(), ['openBrowser' => static fn (): bool => true, 'signInTimeout' => 0.3]);
        $started = microtime(true);
        try {
            $sk->signIn(method: 'loopback');
            self::fail('no timeout');
        } catch (SponsorkitError $e) {
            self::assertSame(SponsorkitError::TIMEOUT, $e->errorCode());
        }
        self::assertLessThan(3, microtime(true) - $started);
    }

    public function testLoopbackReceivesTheCodeAndIgnoresMalformedCallbacks(): void
    {
        $t = new FakeTransport([FakeTransport::json(200, ['sessionToken' => self::TOKEN, 'expiresAt' => '2027-06-01T00:00:00Z', 'result' => self::apiResult()])]);
        $statuses = [];
        $opener = static function (string $url) use (&$statuses): bool {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
            $redirect = $q['redirect_uri'];
            // A background "browser": a stray request first, then the real callback.
            $script = sprintf(
                'foreach ([%s, %s] as $u) { $c = curl_init($u); curl_setopt($c, CURLOPT_RETURNTRANSFER, true); curl_setopt($c, CURLOPT_PROXY, ""); curl_exec($c); echo curl_getinfo($c, CURLINFO_RESPONSE_CODE), "\n"; }',
                var_export($redirect, true),
                var_export($redirect . '?code=skc_loop', true),
            );
            $statuses[] = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w']], $pipes);
            $statuses[] = $pipes[1];
            return true;
        };
        $sk = $this->sdk($t, ['openBrowser' => $opener]);
        $sk->signIn(method: 'loopback');
        self::assertSame("400\n200\n", stream_get_contents($statuses[1]));
        proc_close($statuses[0]);
        self::assertSame('skc_loop', json_decode((string) $t->requests[0]['body'], true)['code']);
    }

    public function testDisabledBeatsMockAndTouchesNothing(): void
    {
        $sk = new Sponsorkit(github: 'octocat', mock: 'active-monthly', env: ['SPONSORKIT_DISABLE' => 'TRUE'], storageDir: $this->dir);
        $r = $sk->getFinancialContribution();
        self::assertTrue($r->disabled);
        self::assertFalse($r->mock);
        self::assertFalse($sk->nag('n', every: 1)->due(force: true));
        self::assertThrowsCode(SponsorkitError::DISABLED, static fn () => $sk->signIn());
    }

    public function testEnvFlagsReplaceTheProcessEnvironment(): void
    {
        putenv('SPONSORKIT_DISABLE=1');
        try {
            self::assertFalse((new Sponsorkit(github: 'octocat', env: ['SPONSORKIT_DISABLE' => 'false'], storage: new MemoryStorage()))->isDisabled());
            self::assertTrue((new Sponsorkit(github: 'octocat', storage: new MemoryStorage()))->isDisabled());
        } finally {
            putenv('SPONSORKIT_DISABLE');
        }
    }

    public function testBaseUrlsAndCheckoutUrl(): void
    {
        $sk = new Sponsorkit(github: 'octocat', apiBaseUrl: 'HTTP://Example.com:80/', env: []);
        self::assertSame('http://example.com/checkout/?targets=github%3Aoctocat', $sk->checkoutUrl());
        $sk = new Sponsorkit(github: 'octocat', apiBaseUrl: 'https://api.example.com', siteBaseUrl: 'https://site.example.com/base//', env: []);
        self::assertSame('https://site.example.com/base/checkout/?targets=github%3Aoctocat&frequency=yearly', $sk->checkoutUrl(frequency: 'yearly'));
        self::assertStringStartsWith('https://ffmathy.github.io/sponsorkit/checkout/?', (new Sponsorkit(github: 'x', siteBaseUrl: '', env: []))->checkoutUrl());
        foreach (['ftp://x', 'https://x/?q=1', 'https://user@x', 'https://x/#f', 'not a url'] as $bad) {
            try {
                new Sponsorkit(github: 'octocat', apiBaseUrl: $bad);
                self::fail("accepted {$bad}");
            } catch (SponsorkitError $e) {
                self::assertSame(SponsorkitError::INVALID_CONFIG, $e->errorCode());
            }
        }
    }

    public function testOptionValidation(): void
    {
        foreach ([['cacheTtl' => -1], ['signInTimeout' => 0], ['signInMethod' => 'popup'], ['appName' => str_repeat('a', 65)], ['appName' => "bad\x07"], ['mock' => 'nope'], ['github' => null]] as $opts) {
            try {
                new Sponsorkit(...$opts + ['github' => 'octocat', 'env' => []]);
                self::fail('accepted ' . json_encode($opts));
            } catch (SponsorkitError $e) {
                self::assertSame(SponsorkitError::INVALID_CONFIG, $e->errorCode());
            }
        }
    }

    public function testNagCountsOncePerProcessAndHonoursOrEvery(): void
    {
        $now = new \DateTimeImmutable('2026-12-01T00:00:00Z');
        $clock = static function () use (&$now): \DateTimeImmutable {
            return $now;
        };
        $sk = new Sponsorkit(github: 'octocat', env: [], storage: new MemoryStorage(), clock: $clock, interactive: true, transport: new FakeTransport());
        $nag = $sk->nag('n', every: 2, orEvery: 'P1D');
        self::assertFalse($nag->due());
        self::assertFalse($nag->due()); // still one run in this process
        Sponsorkit::resetProcessState();
        self::assertTrue($nag->due());
        self::assertFalse($nag->due(static fn (ContributionResult $fc): bool => false));
        $nag->shown();
        Sponsorkit::resetProcessState();
        self::assertFalse($nag->due());
        $now = $now->modify('+25 hours');
        self::assertTrue($nag->due());
    }

    public function testNagIsSuppressedWhenNotInteractiveUnlessForced(): void
    {
        $sk = new Sponsorkit(github: 'octocat', env: ['CI' => '1'], storage: new MemoryStorage(), interactive: true);
        $nag = $sk->nag('n', every: 1);
        self::assertFalse($nag->due());
        self::assertTrue($nag->due(force: true));
    }

    public function testDurations(): void
    {
        self::assertSame(7 * 86400.0, \Sponsorkit\Nag::parseDuration('P7D'));
        self::assertSame(12 * 3600.0, \Sponsorkit\Nag::parseDuration('pt12h'));
        self::assertSame(90.0, \Sponsorkit\Nag::parseDuration(new \DateInterval('PT1M30S')));
        foreach (['P', 'PT', 'P1DT', '7 days', 'P-1D'] as $bad) {
            try {
                \Sponsorkit\Nag::parseDuration($bad);
                self::fail("accepted {$bad}");
            } catch (SponsorkitError $e) {
                self::assertSame(SponsorkitError::INVALID_CONFIG, $e->errorCode());
            }
        }
    }

    public function testMockSignInCheckoutSignOut(): void
    {
        $sk = new Sponsorkit(github: 'octocat', openCollective: 'oc', mock: 'signed-out', env: ['SPONSORKIT_MOCK' => 'org']);
        self::assertFalse($sk->isSignedIn());
        $sk->signIn();
        self::assertSame([], $sk->getFinancialContribution()->contributions);
        $r = $sk->openCheckout(provider: 'open-collective', amount: 1000, currency: 'EUR', frequency: 'yearly');
        self::assertSame('contributed', $r->status);
        self::assertSame('con_open-collective_mock_checkout', $r->contribution?->id);
        self::assertSame('open-collective:oc', $r->contribution?->target);
        self::assertCount(1, $sk->getFinancialContribution()->active());
        $sk->signOut();
        self::assertFalse($sk->getFinancialContribution()->signedIn);
    }

    public function testVerifySession(): void
    {
        $ok = new FakeTransport([FakeTransport::json(200, self::apiResult())]);
        self::assertTrue(Server::verifySession(self::TOKEN, ['github' => 'OctoCat'], transport: $ok)->signedIn);
        foreach ([
            [FakeTransport::json(200, self::apiResult()), ['github' => 'other'], SponsorkitError::TARGETS_MISMATCH],
            [FakeTransport::json(401, ['code' => 'session_invalid']), 'github:octocat', SponsorkitError::SESSION_INVALID],
            [FakeTransport::json(503, ['code' => 'internal']), ['github:octocat'], SponsorkitError::NETWORK_ERROR],
            [new TransportException('down'), ['github' => 'octocat'], SponsorkitError::NETWORK_ERROR],
            [FakeTransport::json(200, ['nope' => true]), ['github' => 'octocat'], SponsorkitError::NETWORK_ERROR],
        ] as [$response, $targets, $code]) {
            try {
                Server::verifySession(self::TOKEN, $targets, transport: new FakeTransport([$response]));
                self::fail("no {$code}");
            } catch (SponsorkitError $e) {
                self::assertSame($code, $e->errorCode());
            }
        }
        try {
            Server::verifySession('sks_x', ['github' => 'octocat'], transport: new FakeTransport([FakeTransport::json(429, [], ['Retry-After' => '1e400'])]));
        } catch (SponsorkitError $e) {
            self::assertSame(SponsorkitError::NETWORK_ERROR, $e->errorCode());
            self::assertNull($e->retryAfter, 'a non-finite Retry-After is ignored');
        }
        try {
            Server::verifySession('sks_x', ['github' => 'octocat'], transport: new FakeTransport([FakeTransport::json(429, [], ['Retry-After' => '999999999'])]));
        } catch (SponsorkitError $e) {
            self::assertSame(86400.0, $e->retryAfter);
        }
        self::assertThrowsCode(
            SponsorkitError::SESSION_INVALID,
            static fn () => Server::verifySession("sks_bad token\u{e9}", ['github' => 'octocat'], transport: new FakeTransport()),
        );
    }

    private static function assertThrowsCode(string $code, \Closure $fn): void
    {
        try {
            $fn();
            self::fail("no {$code}");
        } catch (SponsorkitError $e) {
            self::assertSame($code, $e->errorCode());
        }
    }

    public function testGetCodeReturnsTheStringCode(): void
    {
        $e = new SponsorkitError(SponsorkitError::TIMEOUT, 'slow', retryAfter: 3.0);
        self::assertSame('timeout', $e->getCode());
        self::assertSame('slow', $e->getMessage());
        self::assertSame(3.0, $e->retryAfter);
    }

    public function testStorageFileHasNoTempFilesAndIsObjectShaped(): void
    {
        $s = new FileStorage($this->dir);
        $state = new StoredState();
        $state->nags['0'] = ['runs' => 1, 'lastShown' => null];
        $s->write('k', $state->dump());
        self::assertSame('{"v":1,"nags":{"0":{"runs":1,"lastShown":null}}}', $s->read('k'));
        self::assertSame([], glob($this->dir . '/*.tmp'));
        $s->delete('k');
        self::assertNull($s->read('k'));
        $s->delete('k');
    }

    public function testNoHomeFallsBackToMemory(): void
    {
        self::assertNull(FileStorage::defaultDirectory(['HOME' => 'relative/path']));
        self::assertNull(FileStorage::defaultDirectory([]));
    }

    public function testResponseHeadersAreCaseInsensitive(): void
    {
        $r = new HttpResponse(200, ['Retry-After' => '5'], '');
        self::assertSame('5', $r->header('retry-after'));
        self::assertNull($r->json());
    }
}
