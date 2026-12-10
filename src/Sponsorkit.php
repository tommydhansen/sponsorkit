<?php

declare(strict_types=1);

namespace Sponsorkit;

use Sponsorkit\Http\CurlTransport;
use Sponsorkit\Http\HttpResponse;
use Sponsorkit\Http\HttpTransport;
use Sponsorkit\Http\TransportException;
use Sponsorkit\Internal\BrowserLaunch;
use Sponsorkit\Internal\LoopbackReceiver;
use Sponsorkit\Internal\Mock;
use Sponsorkit\Internal\ProcessState;
use Sponsorkit\Internal\StateStore;
use Sponsorkit\Internal\StoredState;
use Sponsorkit\Internal\Util;
use Sponsorkit\Storage\FileStorage;
use Sponsorkit\Storage\MemoryStorage;
use Sponsorkit\Storage\Storage;

/**
 * Reports what the current user contributed to your accounts, and sends them to contribute
 * (SPEC §7.1).
 *
 * ```php
 * use Sponsorkit\Sponsorkit;
 *
 * $sk = new Sponsorkit(github: 'octocat', openCollective: 'my-project', appName: 'my-cli');
 * $fc = $sk->getFinancialContribution();
 * if ($fc->signedIn && $fc->active() === []) {
 *     echo "Enjoying my-cli? Support it: {$sk->checkoutUrl(frequency: 'monthly')}\n";
 * }
 * ```
 *
 * Every method is synchronous. Sign-in and checkout block while they wait for the browser; pass a
 * {@see Cancellation} to abandon them.
 */
final class Sponsorkit
{
    /** The SDK version. */
    public const VERSION = '1.0.0';
    /** Default `signInTimeout` in seconds (PROTOCOL §7). */
    public const SIGN_IN_TIMEOUT = 300.0;
    /** Default `openCheckout()` polling timeout in seconds (SPEC §7.3). */
    public const CHECKOUT_TIMEOUT = 600.0;
    /** Sign-in methods. */
    public const SIGN_IN_METHODS = ['auto', 'loopback', 'paste'];
    /** The environment variables the `env` option replaces. */
    public const ENV_VARIABLES = ['SPONSORKIT_DISABLE', 'SPONSORKIT_MOCK', 'SPONSORKIT_NO_NAG', 'SPONSORKIT_DEV_CHECKS', 'CI'];

    private const USER_AGENT = 'sponsorkit-php/' . self::VERSION;
    private const POLL = 0.05;

    /** @var list<Target> */
    private readonly array $targetList;
    private readonly string $param;
    private readonly string $hash;
    /** @var array<string, string>|null */
    private readonly ?array $env;
    private readonly string $api;
    private readonly string $site;
    private readonly ?string $appName;
    private readonly string $signInMethod;
    private readonly float $cacheTtl;
    private readonly float $signInTimeout;
    private readonly ?bool $interactive;
    private readonly float $pollInterval;
    private readonly float $requestTimeout;
    private readonly ?\Closure $openBrowser;
    private readonly ?\Closure $promptForCode;
    private readonly ?\Closure $clock;
    private readonly bool $disabled;
    private readonly bool $devChecks;
    private readonly StateStore $store;
    private readonly string $storageId;
    private ?HttpTransport $transport;
    /** @var array{signedIn: bool, contributions: list<Contribution>}|null */
    private ?array $mockState = null;

    /**
     * @param string|null $github GitHub Sponsors login to check (user or organization).
     * @param string|null $openCollective Open Collective slug to check. At least one target is required.
     * @param string|null $appName Shown on the consent page as "says it is" (1–64 characters).
     * @param int|float $cacheTtl Seconds a result is served from the local cache without calling the API (minimum 60).
     * @param string|array{contributions: list<array<string, mixed>|Contribution>}|null $mock A mock preset
     *     (`signed-out`, `none`, `active-monthly`, `one-time`, `cancelled`, `org`) or
     *     `['contributions' => [...]]`. No network or disk access. Overrides `SPONSORKIT_MOCK`.
     * @param Storage|null $storage A custom storage backend.
     * @param string|null $storageDir Directory for the storage files (default: the per-user config directory).
     * @param string|null $apiBaseUrl Sponsorkit API origin (default `https://api.sponsorkit.io`). For self-hosting and tests.
     * @param string|null $siteBaseUrl Sponsorkit site base URL for the sign-in and checkout pages. Default:
     *     `apiBaseUrl` when that is set, else `https://ffmathy.github.io/sponsorkit`. Null and "" count as unset.
     * @param (callable(string): mixed)|null $openBrowser Replaces the system browser. Returning `false` or
     *     throwing means the browser could not be opened. It must not block until the page has loaded:
     *     the loopback receiver only serves the callback once it returns.
     * @param (callable(string): string)|null $promptForCode Returns the code the user pasted (paste-back
     *     sign-in); receives the paste URL. Default: read a line from stdin.
     * @param string $signInMethod `auto` (default), `loopback` or `paste`.
     * @param int|float $signInTimeout Seconds to wait for a sign-in before throwing `timeout` (default 300).
     * @param bool|null $interactive Overrides the stdout/stderr TTY check of the nag helper.
     * @param array<string, string>|null $env Where `SPONSORKIT_DISABLE`, `SPONSORKIT_MOCK`,
     *     `SPONSORKIT_NO_NAG`, `SPONSORKIT_DEV_CHECKS` and `CI` are read (default: the process
     *     environment). An array given here *replaces* the process environment for these variables.
     * @param bool|null $devChecks Force the dev-time target existence check on or off. Default: on when
     *     `SPONSORKIT_DEV_CHECKS` is set.
     * @param int|float $checkoutPollInterval Seconds between checks while waiting for a checkout (default 60).
     * @param (callable(): \DateTimeInterface)|null $clock Returns the current time; injectable for tests.
     * @param int|float $requestTimeout Timeout in seconds for every HTTP request (default 30; 0 disables it).
     * @param HttpTransport|null $transport Sends the HTTP requests (default: {@see CurlTransport}).
     *
     * @throws SponsorkitError invalid_config for missing or malformed targets and invalid options.
     */
    public function __construct(
        ?string $github = null,
        ?string $openCollective = null,
        ?string $appName = null,
        int|float $cacheTtl = 3600,
        string|array|null $mock = null,
        ?Storage $storage = null,
        ?string $storageDir = null,
        ?string $apiBaseUrl = null,
        ?string $siteBaseUrl = null,
        ?callable $openBrowser = null,
        ?callable $promptForCode = null,
        string $signInMethod = 'auto',
        int|float $signInTimeout = self::SIGN_IN_TIMEOUT,
        ?bool $interactive = null,
        ?array $env = null,
        ?bool $devChecks = null,
        int|float $checkoutPollInterval = 60,
        ?callable $clock = null,
        int|float $requestTimeout = Util::DEFAULT_REQUEST_TIMEOUT,
        ?HttpTransport $transport = null,
    ) {
        $this->targetList = Target::fromOptions($github, $openCollective);
        $this->param = Target::param($this->targetList);
        $this->hash = Target::hash($this->targetList);
        $this->env = $env;
        [$this->api, $this->site] = Util::resolveBaseUrls($apiBaseUrl, $siteBaseUrl);
        if ($appName !== null && $appName !== '') {
            $length = function_exists('mb_strlen') ? mb_strlen($appName, 'UTF-8') : strlen($appName);
            if (!mb_check_encoding($appName, 'UTF-8') || $length > 64 || preg_match('/[\p{Cc}\p{Cf}]/u', $appName) === 1) {
                throw new SponsorkitError(
                    SponsorkitError::INVALID_CONFIG,
                    'appName must be 1-64 characters without control or format characters',
                );
            }
        }
        $this->appName = $appName === '' ? null : $appName;
        if (!in_array($signInMethod, self::SIGN_IN_METHODS, true)) {
            throw new SponsorkitError(SponsorkitError::INVALID_CONFIG, "Unknown signInMethod \"{$signInMethod}\"");
        }
        $this->signInMethod = $signInMethod;
        $this->cacheTtl = max(60.0, Util::seconds($cacheTtl, 'cacheTtl', true));
        $this->signInTimeout = Util::seconds($signInTimeout, 'signInTimeout');
        $this->interactive = $interactive;
        $this->pollInterval = Util::seconds($checkoutPollInterval, 'checkoutPollInterval');
        $this->requestTimeout = Util::seconds($requestTimeout, 'requestTimeout', true);
        $this->openBrowser = $openBrowser === null ? null : \Closure::fromCallable($openBrowser);
        $this->promptForCode = $promptForCode === null ? null : \Closure::fromCallable($promptForCode);
        $this->clock = $clock === null ? null : \Closure::fromCallable($clock);
        $this->transport = $transport;

        $this->disabled = Util::flag($this->envVar('SPONSORKIT_DISABLE'));
        $mockValue = $mock ?? (($m = $this->envVar('SPONSORKIT_MOCK')) !== null && $m !== '' ? $m : null);
        $parsedMock = $mockValue !== null ? Mock::parseOption($mockValue) : null;
        if ($parsedMock !== null && !$this->disabled) {
            $r = Mock::result($this->targetList, $parsedMock);
            $this->mockState = ['signedIn' => $r->signedIn, 'contributions' => $r->contributions];
        }
        $this->devChecks = $devChecks ?? Util::flag($this->envVar('SPONSORKIT_DEV_CHECKS'));

        if ($this->mockState !== null || $this->disabled) {
            $backend = new MemoryStorage(); // mock and disabled modes never touch the disk
        } elseif ($storage !== null) {
            $backend = $storage;
        } elseif ($storageDir !== null && $storageDir !== '') {
            $backend = new FileStorage($storageDir);
        } else {
            $directory = FileStorage::defaultDirectory();
            // PROTOCOL §7.0: no per-user config directory (e.g. HOME unset). Never use the cwd.
            $backend = $directory === null ? new MemoryStorage() : new FileStorage($directory);
        }
        $this->storageId = $backend instanceof FileStorage ? 'file:' . $backend->directory : 'object:' . spl_object_hash($backend);
        $this->store = new StateStore($backend, $this->hash);
    }

    /**
     * Forget per-process memo state, as if the app had been restarted: the nag runs already counted
     * in this process, the dev-time target check memo and the `Retry-After` memo. Intended for tests
     * and long-running workers that serve one "run" per job.
     */
    public static function resetProcessState(): void
    {
        ProcessState::reset();
    }

    /** @return list<string> The canonical target strings, e.g. `["github:octocat"]`. */
    public function targets(): array
    {
        return array_map('strval', $this->targetList);
    }

    /** The canonical target param used in URLs. */
    public function targetsParam(): string
    {
        return $this->param;
    }

    /** The `targets_hash` that keys local storage. */
    public function targetsHash(): string
    {
        return $this->hash;
    }

    /** Whether `SPONSORKIT_DISABLE` is set. */
    public function isDisabled(): bool
    {
        return $this->disabled;
    }

    /** Whether mock mode is on (and not overridden by `SPONSORKIT_DISABLE`). */
    public function isMock(): bool
    {
        return $this->mockState !== null;
    }

    // ------------------------------------------------------------------ status

    /** Whether a session token is stored for this target set. No network access. */
    public function isSignedIn(): bool
    {
        if ($this->disabled) {
            return false;
        }
        if ($this->mockState !== null) {
            return $this->mockState['signedIn'];
        }
        return $this->store->read()->sessionToken !== null;
    }

    /**
     * What the current user has contributed to the targets.
     *
     * Served from the local cache when it is younger than `$cacheTtl` seconds (default: the
     * instance's `cacheTtl`; 0 always refreshes). Never throws for network or server problems: the
     * cached result is returned with `stale: true` instead, or a signed-in empty result when nothing
     * is cached. An invalid session signs the user out.
     *
     * @throws SponsorkitError only `invalid_config` from the dev-time target check.
     */
    public function getFinancialContribution(int|float|null $cacheTtl = null): ContributionResult
    {
        if ($this->disabled) {
            return $this->emptyResult(disabled: true);
        }
        if ($this->mockState !== null) {
            return $this->mockNow();
        }
        $this->devCheck();
        $stored = $this->store->read();
        $token = $stored->sessionToken;
        if ($token === null) {
            return $this->emptyResult();
        }
        $ttl = $cacheTtl === null ? $this->cacheTtl : (is_finite((float) $cacheTtl) ? max(0.0, (float) $cacheTtl) : $this->cacheTtl);
        $cache = $stored->cache;
        $now = $this->nowTs();
        if ($cache !== null && $ttl > 0) {
            $cachedAt = Util::parseIso($stored->cacheStoredAt);
            if ($cachedAt !== null && $now - Util::timestamp($cachedAt) < $ttl) {
                return $cache->with(fromCache: true);
            }
        }
        $fallback = fn (): ContributionResult => $cache !== null
            ? $cache->with(fromCache: true, stale: true)
            : $this->emptyResult(signedIn: true, stale: true);

        $memo = $this->api . ' ' . $this->param;
        if ((ProcessState::$retryUntil[$memo] ?? 0.0) > $now) {
            return $fallback();
        }
        try {
            $res = $this->request('GET', '/api/v1/contributions', ['Authorization' => "Bearer {$token}"]);
        } catch (TransportException) {
            return $fallback();
        }
        if ($res->status === 401) {
            // Only clear the token this request used: another process may have replaced it.
            $this->clearSession($token);
            return $this->emptyResult();
        }
        if ($res->status === 429) {
            $delay = Util::parseRetryAfter($res->header('retry-after'), $now) ?? Util::DEFAULT_RETRY_AFTER;
            ProcessState::$retryUntil[$memo] = $now + $delay;
            return $fallback();
        }
        if ($res->status !== 200) {
            return $fallback();
        }
        try {
            $result = ContributionResult::fromArray($res->json())->with(fromCache: false);
        } catch (\UnexpectedValueException|\TypeError) {
            return $fallback();
        }
        $unavailable = $result->unavailable ?? [];
        if ($unavailable !== []) {
            $contributions = $result->contributions;
            if ($cache !== null) {
                $have = array_map(static fn (Contribution $c): string => $c->id, $contributions);
                foreach ($cache->contributions as $c) {
                    if (in_array($c->provider, $unavailable, true) && !in_array($c->id, $have, true)) {
                        $contributions[] = $c;
                    }
                }
            }
            $result = $result->with(stale: true, contributions: $contributions);
        }
        $header = $res->header('sponsorkit-session');
        $renewed = Util::isSessionToken($header) ? $header : null;
        $storedAt = Util::iso($this->now());
        $this->safeUpdate(static function (StoredState $s) use ($token, $renewed, $result, $storedAt): bool {
            // PROTOCOL §7.0: write back only while the stored token is still the one this request
            // used. Another process may have signed out, signed in again or renewed it meanwhile.
            if ($s->sessionToken !== $token) {
                return false;
            }
            if ($renewed !== null) {
                $s->sessionToken = $renewed;
            }
            $s->cache = $result;
            $s->cacheStoredAt = $storedAt;
            return true;
        });
        return $result;
    }

    // ------------------------------------------------------------------ sign-in

    /**
     * Sign the user in, or add another provider identity when already signed in.
     *
     * Opens the consent page in the browser (loopback) or prints a URL and asks for the code
     * (paste-back). `$provider` skips the provider picker; signing in with a second provider adds
     * that identity to the existing session. Returns the fresh result, which is also cached.
     *
     * @param string|null $provider `github` or `open-collective`.
     * @param string|null $method Overrides the `signInMethod` option for this call.
     * @param int|float|null $timeout Overrides the `signInTimeout` option for this call (seconds).
     * @param Cancellation|null $cancel Abandons the sign-in (`cancelled`).
     *
     * @throws SponsorkitError `disabled`, `invalid_config`, `access_denied`, `invalid_state`,
     *     `provider_error`, `invalid_code`, `network_error`, `timeout` or `cancelled`.
     */
    public function signIn(
        ?string $provider = null,
        ?string $method = null,
        int|float|null $timeout = null,
        ?Cancellation $cancel = null,
    ): ContributionResult {
        if ($this->disabled) {
            throw new SponsorkitError(SponsorkitError::DISABLED, 'Sponsorkit is disabled (SPONSORKIT_DISABLE)');
        }
        $provider = $this->checkProvider($provider);
        [$limit, $label] = $timeout === null
            ? [$this->signInTimeout, 'signInTimeout']
            : [Util::seconds($timeout, 'timeout'), 'timeout'];
        if ($this->mockState !== null) {
            if (!$this->mockState['signedIn']) {
                $this->mockState = ['signedIn' => true, 'contributions' => []];
            }
            return $this->mockNow();
        }
        $this->devCheck();
        $verifier = Pkce::generateCodeVerifier();
        $params = ['targets' => $this->param, 'challenge' => Pkce::codeChallenge($verifier)];
        if ($provider !== null) {
            $params['provider'] = $provider;
        }
        if ($this->isSignedIn()) {
            $params['add'] = '1';
        }
        $code = $this->acquireCode('/connect/', $params, $method, Util::monotonic() + $limit, $cancel, null, sprintf('%g s (%s)', $limit, $label));
        return $this->exchange($code, $verifier);
    }

    // ------------------------------------------------------------------ checkout

    /**
     * A link to the checkout page that needs no sign-in. Offline and synchronous; suitable for nags,
     * READMEs and `--help` output. `$amount` is in minor units (cents).
     *
     * @throws SponsorkitError `invalid_config` for a provider that is not configured, a frequency other
     *     than `one_time`/`monthly`/`yearly`, an amount that is not a positive integer, or a currency
     *     that is not three uppercase letters.
     */
    public function checkoutUrl(
        ?string $provider = null,
        ?int $amount = null,
        ?string $currency = null,
        ?string $frequency = null,
    ): string {
        $query = ['targets' => $this->param] + $this->checkoutParams($provider, $amount, $currency, $frequency);
        return Util::buildUrl($this->site, '/checkout/', $query);
    }

    /**
     * Send the user to contribute, then wait for the new contribution to show up (SPEC §7.3).
     *
     * Signs in first if needed (so the contribution can be detected; bounded by `signInTimeout`),
     * opens the checkout page, then re-checks every `$pollInterval` seconds (default:
     * `checkoutPollInterval`) until a new or changed contribution appears. `$timeout` (seconds,
     * default 10 minutes) covers only that polling phase. Returns status `unknown` when polling
     * times out or `$cancel` fires during either phase; it does not throw for those.
     *
     * @throws SponsorkitError `disabled`, `invalid_config` or a sign-in error (including `timeout`
     *     when the sign-in phase exceeds `signInTimeout`).
     */
    public function openCheckout(
        ?string $provider = null,
        ?int $amount = null,
        ?string $currency = null,
        ?string $frequency = null,
        int|float $timeout = self::CHECKOUT_TIMEOUT,
        ?Cancellation $cancel = null,
        ?string $method = null,
        int|float|null $pollInterval = null,
    ): CheckoutResult {
        if ($this->disabled) {
            throw new SponsorkitError(SponsorkitError::DISABLED, 'Sponsorkit is disabled (SPONSORKIT_DISABLE)');
        }
        $opts = $this->checkoutParams($provider, $amount, $currency, $frequency);
        $interval = $pollInterval === null ? $this->pollInterval : Util::seconds($pollInterval, 'pollInterval');
        $timeout = Util::seconds($timeout, 'timeout');
        if ($this->mockState !== null) {
            $c = Mock::checkoutContribution(
                $this->targetList,
                $opts['provider'] ?? null,
                $amount,
                $currency,
                $frequency,
            );
            $kept = $this->mockState['signedIn']
                ? array_values(array_filter($this->mockState['contributions'], static fn (Contribution $x): bool => $x->id !== $c->id))
                : [];
            $kept[] = $c;
            $this->mockState = ['signedIn' => true, 'contributions' => $kept];
            return new CheckoutResult(CheckoutResult::CONTRIBUTED, $c);
        }
        $this->devCheck();
        $query = ['targets' => $this->param] + $opts;
        if ($this->isSignedIn()) {
            $baseline = $this->store->read()->cache ?? $this->getFinancialContribution(0);
            $url = Util::buildUrl($this->site, '/checkout/', $query);
            if (!$this->startBrowser($url)->wait()) {
                Util::stderr("Open this URL in a browser to contribute:\n\n  {$url}\n\n");
            }
        } else {
            $verifier = Pkce::generateCodeVerifier();
            // PROTOCOL §7.1 item 17: the redirect carries exactly the checkout params + step=choose.
            $continue = Util::buildUrl($this->site, '/checkout/', $query + ['step' => 'choose']);
            try {
                $code = $this->acquireCode(
                    '/checkout/',
                    $query + ['challenge' => Pkce::codeChallenge($verifier)],
                    $method,
                    Util::monotonic() + $this->signInTimeout,
                    $cancel,
                    $continue,
                    sprintf('%g s (signInTimeout)', $this->signInTimeout),
                );
            } catch (SponsorkitError $e) {
                if ($e->errorCode() === SponsorkitError::CANCELLED && $cancel?->isCancelled()) {
                    return new CheckoutResult(CheckoutResult::UNKNOWN);
                }
                throw $e;
            }
            $baseline = $this->exchange($code, $verifier);
        }

        $before = [];
        foreach ($baseline->contributions as $c) {
            $before[$c->id] = $c->toArray();
        }
        $deadline = Util::monotonic() + $timeout;
        while (!$cancel?->isCancelled() && Util::monotonic() < $deadline) {
            $result = $this->getFinancialContribution(0);
            foreach ($result->contributions as $c) {
                if (($before[$c->id] ?? null) !== $c->toArray()) {
                    return new CheckoutResult(CheckoutResult::CONTRIBUTED, $c);
                }
            }
            $until = min(Util::monotonic() + $interval, $deadline);
            while (Util::monotonic() < $until) {
                if ($cancel?->isCancelled()) {
                    return new CheckoutResult(CheckoutResult::UNKNOWN);
                }
                usleep((int) (min(self::POLL, max(0.0, $until - Util::monotonic())) * 1e6));
            }
        }
        return new CheckoutResult(CheckoutResult::UNKNOWN);
    }

    // ------------------------------------------------------------------ sign-out

    /**
     * Delete the stored session token and cached result. Nag state is kept. No network access.
     *
     * @throws SponsorkitError `invalid_config` when the stored session cannot be cleared (for example
     *     the storage directory is read-only).
     */
    public function signOut(): void
    {
        if ($this->disabled) {
            return;
        }
        if ($this->mockState !== null) {
            $this->mockState = ['signedIn' => false, 'contributions' => []];
            return;
        }
        $this->clearSession(null, true);
    }

    // ------------------------------------------------------------------ nag

    /**
     * Create a nag helper (SPEC §7.5).
     *
     * @param string $id Names the counter; several nags can coexist.
     * @param int $every Due once this many runs (processes) have counted since it was last shown.
     * @param string|int|float|\DateInterval|null $orEvery Also due once this much time passed since it
     *     was last shown: an ISO-8601 duration such as `P7D`, a {@see \DateInterval} or seconds.
     *
     * @throws SponsorkitError invalid_config
     */
    public function nag(string $id, int $every = 10, string|int|float|\DateInterval|null $orEvery = null): Nag
    {
        if ($id === '') {
            throw new SponsorkitError(SponsorkitError::INVALID_CONFIG, 'nag id must be a non-empty string');
        }
        if ($every < 1) {
            throw new SponsorkitError(SponsorkitError::INVALID_CONFIG, 'every must be a positive integer');
        }
        return new Nag(
            $id,
            $every,
            $orEvery === null ? null : Nag::parseDuration($orEvery),
            fn (Nag $nag, ?callable $predicate, bool $force): bool => $this->nagDue($nag, $predicate, $force),
            fn (Nag $nag) => $this->nagShown($nag),
        );
    }

    private function nagDue(Nag $nag, ?callable $predicate, bool $force): bool
    {
        if ($this->disabled) {
            return false;
        }
        $memo = $this->storageId . "\0" . $this->hash . "\0" . $nag->id;
        if (!isset(ProcessState::$nagCounted[$memo])) {
            ProcessState::$nagCounted[$memo] = true;
            $this->safeUpdate(static function (StoredState $s) use ($nag): void {
                $prev = $s->nags[$nag->id] ?? ['runs' => 0, 'lastShown' => null];
                $s->nags[$nag->id] = ['runs' => $prev['runs'] + 1, 'lastShown' => $prev['lastShown']];
            });
        }
        $interactive = $this->interactive ?? self::isTty();
        if (!$force && (Util::flag($this->envVar('SPONSORKIT_NO_NAG')) || Util::flag($this->envVar('CI')) || !$interactive)) {
            return false;
        }
        $fc = $this->getFinancialContribution();
        if ($predicate !== null && !$predicate($fc)) {
            return false;
        }
        $state = $this->store->read()->nags[$nag->id] ?? ['runs' => 0, 'lastShown' => null];
        if ($state['runs'] >= $nag->every) {
            return true;
        }
        if ($nag->orEvery !== null && $state['lastShown'] !== null) {
            $shownAt = Util::parseIso($state['lastShown']);
            return $shownAt !== null && $this->nowTs() - Util::timestamp($shownAt) >= $nag->orEvery;
        }
        return false;
    }

    private function nagShown(Nag $nag): void
    {
        if ($this->disabled) {
            return;
        }
        $shownAt = Util::iso($this->now());
        $this->safeUpdate(static function (StoredState $s) use ($nag, $shownAt): void {
            $s->nags[$nag->id] = ['runs' => 0, 'lastShown' => $shownAt];
        });
    }

    // ------------------------------------------------------------------ internals

    private function envVar(string $name): ?string
    {
        if ($this->env !== null) {
            $v = $this->env[$name] ?? null;
            return is_string($v) ? $v : null;
        }
        $v = getenv($name);
        return is_string($v) ? $v : null;
    }

    private function now(): \DateTimeImmutable
    {
        $now = $this->clock !== null ? ($this->clock)() : new \DateTimeImmutable('now');
        if (!$now instanceof \DateTimeInterface) {
            throw new SponsorkitError(SponsorkitError::INVALID_CONFIG, 'clock must return a DateTimeInterface');
        }
        return \DateTimeImmutable::createFromInterface($now);
    }

    private function nowTs(): float
    {
        return Util::timestamp($this->now());
    }

    private function emptyResult(bool $signedIn = false, bool $disabled = false, bool $stale = false): ContributionResult
    {
        return new ContributionResult(
            signedIn: $signedIn,
            disabled: $disabled,
            mock: false,
            targets: $this->targets(),
            supporter: null,
            contributions: [],
            fetchedAt: null,
            stale: $stale,
            fromCache: false,
        );
    }

    private function mockNow(): ContributionResult
    {
        assert($this->mockState !== null);
        return $this->mockState['signedIn']
            ? Mock::result($this->targetList, $this->mockState['contributions'])
            : Mock::result($this->targetList, 'signed-out');
    }

    private function transport(): HttpTransport
    {
        return $this->transport ??= new CurlTransport();
    }

    /**
     * @param array<string, string> $headers
     * @throws TransportException
     */
    private function request(string $method, string $path, array $headers = [], mixed $json = null): HttpResponse
    {
        $headers += ['Accept' => 'application/json', 'User-Agent' => self::USER_AGENT];
        $body = null;
        if ($json !== null) {
            $headers['Content-Type'] = 'application/json';
            $body = Util::json($json);
        }
        return $this->transport()->send($method, $this->api . $path, $headers, $body, $this->requestTimeout);
    }

    /** @param callable(StoredState): (bool|null) $fn */
    private function safeUpdate(callable $fn): void
    {
        try {
            $this->store->update($fn);
        } catch (\Throwable) {
            // A storage failure never breaks getFinancialContribution() or the nag helper.
        }
    }

    /** Remove the token and cache; with `$onlyIf`, only while that token is still stored. */
    private function clearSession(?string $onlyIf, bool $strict = false): void
    {
        try {
            if (!$this->store->exists()) {
                return;
            }
            $state = $this->store->read();
            if ($onlyIf !== null && $state->sessionToken !== $onlyIf) {
                return;
            }
            $state->sessionToken = null;
            $state->cache = null;
            $state->cacheStoredAt = null;
            if ($state->isEmpty()) {
                $this->store->storage->delete($this->store->key);
            } else {
                $this->store->storage->write($this->store->key, $state->dump());
            }
        } catch (\Throwable $e) {
            if ($strict) {
                throw new SponsorkitError(
                    SponsorkitError::INVALID_CONFIG,
                    'Could not clear the stored session (check storageDir): ' . $e->getMessage(),
                    previous: $e,
                );
            }
        }
    }

    /** Once per process: throw `invalid_config` if a target does not exist (dev builds only). */
    private function devCheck(): void
    {
        if (!$this->devChecks || $this->disabled || $this->mockState !== null) {
            return;
        }
        $key = $this->api . ' ' . $this->param;
        if (!isset(ProcessState::$devChecks[$key])) {
            ProcessState::$devChecks[$key] = $this->runDevCheck() ?? true;
        }
        $outcome = ProcessState::$devChecks[$key];
        if ($outcome instanceof SponsorkitError) {
            throw new SponsorkitError(SponsorkitError::INVALID_CONFIG, $outcome->getMessage());
        }
    }

    private function runDevCheck(): ?SponsorkitError
    {
        $params = [];
        foreach ($this->targetList as $t) {
            $params[$t->provider] = $t->account;
        }
        try {
            $res = $this->request('GET', Util::buildUrl('', '/api/v1/targets', $params));
        } catch (TransportException) {
            return null; // offline: the check fails open
        }
        $body = $res->json();
        if ($res->status !== 200 || !is_array($body) || !is_array($body['targets'] ?? null)) {
            return null;
        }
        $missing = [];
        foreach ($body['targets'] as $t) {
            if (is_array($t) && ($t['exists'] ?? null) === false) {
                $missing[] = is_string($t['target'] ?? null) ? $t['target'] : '?';
            }
        }
        if ($missing === []) {
            return null;
        }
        return new SponsorkitError(
            SponsorkitError::INVALID_CONFIG,
            'Sponsorkit target(s) ' . implode(', ', $missing) . ' do not exist or have no sponsorship listing',
        );
    }

    private function checkProvider(?string $provider): ?string
    {
        if ($provider === null) {
            return null;
        }
        foreach ($this->targetList as $t) {
            if ($t->provider === $provider) {
                return $provider;
            }
        }
        throw new SponsorkitError(SponsorkitError::INVALID_CONFIG, "Provider \"{$provider}\" is not one of the configured targets");
    }

    /**
     * Validate checkout options (PROTOCOL §7.1 item 16).
     *
     * @return array<string, string>
     * @throws SponsorkitError invalid_config
     */
    private function checkoutParams(?string $provider, ?int $amount, ?string $currency, ?string $frequency): array
    {
        $out = [];
        if (($p = $this->checkProvider($provider)) !== null) {
            $out['provider'] = $p;
        }
        if ($amount !== null) {
            if ($amount <= 0) {
                throw new SponsorkitError(SponsorkitError::INVALID_CONFIG, 'amount must be a positive integer in minor units');
            }
            $out['amount'] = (string) $amount;
        }
        if ($currency !== null) {
            if (preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
                throw new SponsorkitError(SponsorkitError::INVALID_CONFIG, 'currency must be an uppercase ISO 4217 code, e.g. USD');
            }
            $out['currency'] = $currency;
        }
        if ($frequency !== null) {
            if (!in_array($frequency, Contribution::FREQUENCIES, true)) {
                throw new SponsorkitError(
                    SponsorkitError::INVALID_CONFIG,
                    'frequency must be one of ' . implode(', ', Contribution::FREQUENCIES),
                );
            }
            $out['frequency'] = $frequency;
        }
        return $out;
    }

    private function resolveMethod(?string $method): string
    {
        $m = $method ?? $this->signInMethod;
        if (!in_array($m, self::SIGN_IN_METHODS, true)) {
            throw new SponsorkitError(SponsorkitError::INVALID_CONFIG, "Unknown sign-in method \"{$m}\"");
        }
        if ($m !== 'auto' || $this->openBrowser !== null) {
            return $m;
        }
        if (getenv('SSH_CONNECTION') || getenv('SSH_TTY') || !self::hasDisplay()) {
            return 'paste';
        }
        return 'auto';
    }

    /** @param array<string, string> $params */
    private function withApp(array $params): array
    {
        if ($this->appName !== null) {
            $params['app_name'] = $this->appName;
        }
        return $params;
    }

    private function startBrowser(string $url): BrowserLaunch
    {
        if ($this->openBrowser === null) {
            return BrowserLaunch::system($url);
        }
        try {
            return BrowserLaunch::finished(($this->openBrowser)($url) !== false);
        } catch (\Throwable) {
            return BrowserLaunch::finished(false);
        }
    }

    /**
     * Run the browser part of sign-in and return the code.
     *
     * @param array<string, string> $params
     * @throws SponsorkitError
     */
    private function acquireCode(
        string $path,
        array $params,
        ?string $method,
        float $deadline,
        ?Cancellation $cancel,
        ?string $continueUrl,
        string $limit,
    ): string {
        $resolved = $this->resolveMethod($method);
        if ($resolved === 'auto' || $resolved === 'loopback') {
            $code = $this->loopbackCode($path, $params, $resolved === 'auto', $deadline, $cancel, $continueUrl, $limit);
            if ($code !== null) {
                return $code;
            }
        }
        $url = Util::buildUrl($this->site, $path, $this->withApp($params + ['delivery' => 'paste']));
        Util::stderr("To sign in to Sponsorkit, open this URL in a browser on any device:\n\n  {$url}\n\n");
        $code = trim($this->promptUntil($url, $deadline, $cancel, $limit));
        if ($code === '') {
            throw new SponsorkitError(SponsorkitError::CANCELLED, 'No sign-in code was entered');
        }
        return $code;
    }

    /**
     * Loopback sign-in; null means "fall back to paste-back" (`auto` only). PROTOCOL §7.0: a
     * receiver that cannot bind falls back; the callback is accepted while the launcher still
     * runs; a launcher that fails falls back.
     *
     * @param array<string, string> $params
     */
    private function loopbackCode(
        string $path,
        array $params,
        bool $allowFallback,
        float $deadline,
        ?Cancellation $cancel,
        ?string $continueUrl,
        string $limit,
    ): ?string {
        try {
            $receiver = new LoopbackReceiver($continueUrl);
        } catch (\RuntimeException $e) {
            if ($allowFallback) {
                return null;
            }
            throw new SponsorkitError(
                SponsorkitError::PROVIDER_ERROR,
                'Could not start the loopback sign-in receiver on 127.0.0.1: ' . $e->getMessage(),
                previous: $e,
            );
        }
        try {
            $url = Util::buildUrl(
                $this->site,
                $path,
                $this->withApp($params + ['delivery' => 'loopback', 'redirect_uri' => $receiver->redirectUri()]),
            );
            $launch = $this->startBrowser($url);
            $launchPending = true;
            while (true) {
                $outcome = $receiver->outcome();
                if ($outcome === null && $launchPending && ($opened = $launch->poll()) !== null) {
                    $launchPending = false;
                    if (!$opened) {
                        if ($allowFallback) {
                            return null;
                        }
                        Util::stderr("Open this URL in a browser to continue:\n\n  {$url}\n\n");
                    }
                }
                if ($outcome === null) {
                    if ($cancel?->isCancelled()) {
                        throw self::abandoned(true, $limit);
                    }
                    $remaining = $deadline - Util::monotonic();
                    if ($remaining <= 0) {
                        throw self::abandoned(false, $limit);
                    }
                    $receiver->pump(min($remaining, self::POLL));
                    continue;
                }
                if ($outcome['kind'] === 'code') {
                    return $outcome['value'];
                }
                $code = in_array($outcome['value'], [SponsorkitError::ACCESS_DENIED, SponsorkitError::INVALID_STATE, SponsorkitError::PROVIDER_ERROR], true)
                    ? $outcome['value']
                    : SponsorkitError::PROVIDER_ERROR;
                throw new SponsorkitError($code, "Sign-in failed: {$outcome['value']}");
            }
        } finally {
            $receiver->close();
        }
    }

    private static function abandoned(bool $cancelled, string $limit): SponsorkitError
    {
        return $cancelled
            ? new SponsorkitError(SponsorkitError::CANCELLED, 'Sign-in was cancelled')
            : new SponsorkitError(SponsorkitError::TIMEOUT, "Sign-in did not complete within {$limit}");
    }

    /**
     * Ask for the pasted code. The default stdin prompt honours the deadline and cancellation; a
     * custom `promptForCode` is called once and cannot be interrupted.
     */
    private function promptUntil(string $url, float $deadline, ?Cancellation $cancel, string $limit): string
    {
        if ($cancel?->isCancelled()) {
            throw self::abandoned(true, $limit);
        }
        if ($this->promptForCode !== null) {
            $code = ($this->promptForCode)($url);
            return is_string($code) ? $code : '';
        }
        Util::stderr('Paste the sign-in code shown in the browser: ');
        $stdin = defined('STDIN') ? STDIN : @fopen('php://stdin', 'rb');
        if (!is_resource($stdin)) {
            throw new SponsorkitError(SponsorkitError::CANCELLED, 'No sign-in code was entered (no stdin)');
        }
        $line = '';
        while (true) {
            if ($cancel?->isCancelled()) {
                throw self::abandoned(true, $limit);
            }
            $remaining = $deadline - Util::monotonic();
            if ($remaining <= 0) {
                throw self::abandoned(false, $limit);
            }
            $read = [$stdin];
            $write = null;
            $except = null;
            $wait = min($remaining, self::POLL);
            $ready = @stream_select($read, $write, $except, 0, (int) ($wait * 1e6));
            if ($ready === false) {
                // stdin cannot be polled (e.g. Windows consoles): block on a plain read.
                $chunk = fgets($stdin);
                return $chunk === false ? $line : $line . $chunk;
            }
            if ($ready === 0) {
                continue;
            }
            $chunk = fgets($stdin);
            if ($chunk === false) {
                return $line; // EOF
            }
            $line .= $chunk;
            if (str_ends_with($line, "\n")) {
                return $line;
            }
        }
    }

    /** Exchange a sign-in code at `/auth/token`, store the session and cache the result. */
    private function exchange(string $code, string $verifier): ContributionResult
    {
        $body = ['code' => $code, 'codeVerifier' => $verifier];
        $stored = $this->store->read()->sessionToken;
        if ($stored !== null) {
            $body['sessionToken'] = $stored;
        }
        while (true) {
            try {
                $res = $this->request('POST', '/api/v1/auth/token', [], $body);
            } catch (TransportException $e) {
                throw new SponsorkitError(SponsorkitError::NETWORK_ERROR, 'Could not reach the Sponsorkit API: ' . $e->getMessage(), previous: $e);
            }
            $requestId = $res->header('sponsorkit-request-id');
            $data = $res->json();
            if ($res->status === 401 && isset($body['sessionToken'])) {
                // PROTOCOL §7: the stored session is dead. Clear it and retry the same code once
                // without sessionToken, which starts a fresh session with this identity.
                $this->clearSession($body['sessionToken']);
                unset($body['sessionToken']);
                continue;
            }
            if ($res->status === 400 && Util::problemCode($data) === 'invalid_code') {
                throw new SponsorkitError(SponsorkitError::INVALID_CODE, 'The sign-in code was rejected (invalid_code)', $requestId);
            }
            if ($res->status !== 200) {
                throw $this->unexpected($res, 'Sign-in failed', $data);
            }
            try {
                $token = is_array($data) ? ($data['sessionToken'] ?? null) : null;
                if (!Util::isSessionToken($token)) {
                    throw new \UnexpectedValueException('sessionToken is missing or malformed');
                }
                $result = ContributionResult::fromArray($data['result'] ?? null)->with(fromCache: false);
            } catch (\UnexpectedValueException $e) {
                throw new SponsorkitError(SponsorkitError::NETWORK_ERROR, 'Malformed token response: ' . $e->getMessage(), $requestId, previous: $e);
            }
            $storedAt = Util::iso($this->now());
            try {
                // PROTOCOL §7.1 rule 1: cache the token response's result.
                $this->store->update(static function (StoredState $s) use ($token, $result, $storedAt): void {
                    $s->sessionToken = $token;
                    $s->cache = $result;
                    $s->cacheStoredAt = $storedAt;
                });
            } catch (\Throwable $e) {
                throw new SponsorkitError(
                    SponsorkitError::INVALID_CONFIG,
                    'Could not store the session (check storageDir): ' . $e->getMessage(),
                    previous: $e,
                );
            }
            return $result;
        }
    }

    /** `network_error` for a 5xx, 429 or otherwise unexpected API response (PROTOCOL §7). */
    private function unexpected(HttpResponse $res, string $what, mixed $body): SponsorkitError
    {
        return self::unexpectedResponse($res, $what, $body);
    }

    /** @internal Shared with {@see Server}. */
    public static function unexpectedResponse(HttpResponse $res, string $what, mixed $body): SponsorkitError
    {
        $code = Util::problemCode($body);
        return new SponsorkitError(
            SponsorkitError::NETWORK_ERROR,
            "{$what}: unexpected API response ({$res->status}" . ($code !== null ? " {$code}" : '') . ')',
            $res->header('sponsorkit-request-id'),
            Util::parseRetryAfter($res->header('retry-after'), microtime(true)),
        );
    }

    private static function isTty(): bool
    {
        if (!defined('STDOUT') || !defined('STDERR') || !function_exists('stream_isatty')) {
            return false;
        }
        return @stream_isatty(STDOUT) && @stream_isatty(STDERR);
    }

    private static function hasDisplay(): bool
    {
        if (PHP_OS_FAMILY === 'Windows' || PHP_OS_FAMILY === 'Darwin') {
            return true;
        }
        return (bool) getenv('DISPLAY') || (bool) getenv('WAYLAND_DISPLAY');
    }
}
