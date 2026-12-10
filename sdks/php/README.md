# sponsorkit (PHP)

Build **GitHub Sponsors** and **Open Collective** contributions directly into your PHP software.
No Sponsorkit account, no API key, no webhook: name the account(s) you receive sponsorships on, ask
what the current user has contributed, and write your own rule.

```php
use Sponsorkit\Sponsorkit;

$sk = new Sponsorkit(github: 'octocat', openCollective: 'my-project', appName: 'my-cli');

$fc = $sk->getFinancialContribution();
if ($fc->signedIn && $fc->active() === []) {
    showAd();
}
```

- PHP 8.1+, no runtime Composer dependencies (needs `ext-curl` and `ext-json`).
- Synchronous API with named arguments; everything is `final` and `readonly` where it can be.
- Never breaks your app: network and server problems return cached or stale data instead of throwing.
- Passes every scenario of the [conformance kit](../conformance/README.md), like the other SDKs.

## Install

```sh
composer require sponsorkit/sponsorkit
```

## Quickstart (CLI)

```php
use Sponsorkit\Sponsorkit;
use Sponsorkit\SponsorkitError;

$sk = new Sponsorkit(github: 'octocat', appName: 'my-cli');

if (in_array('--sponsor-login', $argv, true)) {
    try {
        $sk->signIn();                       // opens the browser (or prints a URL over SSH)
    } catch (SponsorkitError $e) {
        fwrite(STDERR, "Sign-in failed: {$e->errorCode()}\n");
    }
}

$fc = $sk->getFinancialContribution();       // cached locally for an hour
if ($fc->active() !== []) {
    echo "Thanks for supporting my-cli! ♥\n";
}

if (in_array('--sponsor', $argv, true)) {
    $result = $sk->openCheckout(frequency: 'monthly', amount: 500);   // $5.00/month
    if ($result->status === 'contributed') {
        echo "Thank you! {$result->contribution->amount->value}\n";
    }
}
```

## Web backends: verify a session

A browser or CLI that uses another Sponsorkit SDK can send its session token (`sks_…`) to your PHP
backend. Verifying it needs no key and stores nothing:

```php
use Sponsorkit\Server;
use Sponsorkit\SponsorkitError;

try {
    $fc = Server::verifySession($token, ['github' => 'octocat']);
    $isSupporter = $fc->active() !== [];
} catch (SponsorkitError $e) {
    // session_invalid, targets_mismatch or network_error (with $e->retryAfter)
}
```

## API

### `new Sponsorkit(...)`

Constructing never performs I/O. It throws `SponsorkitError` (`invalid_config`) for missing or
malformed targets and invalid options (even when Sponsorkit is disabled). Pass options as named
arguments.

| Option | Default | Meaning |
|---|---|---|
| `github` / `openCollective` | – | The account(s) you receive sponsorships on. At least one; case and whitespace are normalized. |
| `appName` | `null` | Shown on the consent page as "says it is" (1–64 characters, no control characters). |
| `cacheTtl` | `3600` | Seconds a result is served from the local cache. Values below 60 are raised to 60 (a per-call `cacheTtl` may be any value ≥ 0). |
| `mock` | `null` | Preset name or `['contributions' => [...]]` (see [Mock mode](#mock-mode-and-testing)). |
| `storageDir` | per-user config dir | Where state files live (see [Local storage](#local-storage)). |
| `storage` | `FileStorage($storageDir)` | Custom backend implementing `Sponsorkit\Storage\Storage` (`read`/`write`/`delete`). |
| `apiBaseUrl` | `https://api.sponsorkit.io` | The API origin, used for every API call (`/api/v1/…`). Self-hosting and tests. |
| `siteBaseUrl` | `apiBaseUrl` if that is set, else `https://ffmathy.github.io/sponsorkit` | The site base URL for the sign-in page (`/connect/`), the checkout page and `checkoutUrl()` (`/checkout/`), and the redirect after a loopback checkout sign-in. `null` and `""` count as unset; trailing slashes are trimmed. |
| `signInMethod` | `'auto'` | `'auto'`, `'loopback'` or `'paste'`. |
| `openBrowser` | system launcher | `fn (string $url): bool`; return `false` or throw if it could not open. **It must not block until the page loads**: PHP has no threads, so the loopback receiver serves the callback only after it returns. The default starts `xdg-open` / `open` / `rundll32` (or `$BROWSER`) as a separate process: a non-zero exit counts as failed, still running after 1.5 s counts as opened. |
| `promptForCode` | read a line from stdin | `fn (string $url): string` for paste-back sign-in. |
| `signInTimeout` | `300` | Seconds to wait for a sign-in before throwing `timeout`. |
| `interactive` | TTY detection | Overrides the stdout/stderr TTY check used by the [nag helper](#nag-helper). |
| `env` | the process environment | Where `SPONSORKIT_DISABLE`, `SPONSORKIT_MOCK`, `SPONSORKIT_NO_NAG`, `SPONSORKIT_DEV_CHECKS` and `CI` are read. An array given here **replaces** the process environment for these variables (it is not merged). A variable counts as set when it is non-empty and not `0`/`false`. |
| `devChecks` | on if `SPONSORKIT_DEV_CHECKS` is set | Check once per process that the targets exist (`GET /api/v1/targets`); throws `invalid_config` on the first call that does I/O. `true`/`false` forces it. PHP has no implicit development signal. |
| `checkoutPollInterval` | `60` | Seconds between checks while waiting for a checkout. |
| `clock` | `new DateTimeImmutable()` | `fn (): DateTimeInterface`; injectable time source (cache TTL, nag, `Retry-After`). |
| `requestTimeout` | `30` | Timeout in seconds for every HTTP request (`0` disables it). A timeout is a network error. |
| `transport` | `CurlTransport` | A `Sponsorkit\Http\HttpTransport` for proxies, a framework HTTP client or tests. |

### Methods

| Method | Returns | Notes |
|---|---|---|
| `getFinancialContribution(?cacheTtl)` | `ContributionResult` | Never throws for network or server problems (only `invalid_config` from the dev-time check). |
| `isSignedIn()` | `bool` | No network access. |
| `signIn(provider:, method:, timeout:, cancel:)` | `ContributionResult` | Loopback (opens the browser) or paste-back. Signing in again with another provider adds that identity. |
| `openCheckout(provider:, amount:, currency:, frequency:, timeout: 600, cancel:, method:, pollInterval:)` | `CheckoutResult` | Signs in first if needed, opens the checkout, then polls until a new or changed contribution appears (`contributed`) or `timeout`/`cancel` (`unknown`). |
| `checkoutUrl(provider:, amount:, currency:, frequency:)` | `string` | Offline link to the checkout page (no sign-in). `amount` is in minor units. |
| `signOut()` | `void` | Deletes the token and cache; keeps nag state. |
| `nag(id, every: 10, orEvery: null)` | `Nag` | See [Nag helper](#nag-helper). |
| `Sponsorkit::resetProcessState()` | `void` | Forget per-process memo state (nag run counted, dev check, `Retry-After`): for tests and long-running workers. |

`ContributionResult` has the public read-only properties of [SPEC §5.1](../../docs/SPEC.md) in
camelCase (`signedIn`, `supporter`, `contributions`, `fromCache`, …) and the helpers `active()`,
`recurring()`, `oneTime()`, `byProvider($p)` and `direct()`. They filter; they never sum across
providers or currencies. `json_encode($result)` gives the wire form.

### Errors

Every error is a `Sponsorkit\SponsorkitError`. `errorCode()` (and, like `PDOException`, `getCode()`)
returns one of the string constants: `invalid_config`, `disabled`, `access_denied`, `invalid_state`,
`provider_error`, `invalid_code`, `cancelled`, `timeout`, `network_error`, `session_invalid`,
`targets_mismatch`. `network_error` carries `$e->retryAfter` (seconds) when the API sent
`Retry-After`; `$e->requestId` carries `Sponsorkit-Request-Id`.

### Cancellation

PHP has no threads, so sign-in and checkout poll a `Sponsorkit\Cancellation` about every 50 ms.
`CancellationToken` cancels when you call `cancel()` (for example from a signal handler) or after a
delay:

```php
use Sponsorkit\CancellationToken;

pcntl_async_signals(true);
$cancel = new CancellationToken();
pcntl_signal(SIGINT, fn () => $cancel->cancel());
$sk->signIn(cancel: $cancel);                                        // throws `cancelled`

$sk->openCheckout(cancel: CancellationToken::afterSeconds(120));     // returns status `unknown`
```

The default stdin prompt honours the deadline and cancellation. A custom `promptForCode` is called
once and cannot be interrupted.

## Nag helper

```php
$nag = $sk->nag('my-cli', every: 10, orEvery: 'P7D');
if ($nag->due(fn ($fc) => $fc->active() === [])) {
    fwrite(STDERR, "Enjoying my-cli? Support it: {$sk->checkoutUrl(frequency: 'monthly')}\n");
    $nag->shown();
}
```

The run counter goes up once per process per `id`. `due()` is false when `SPONSORKIT_DISABLE`,
`SPONSORKIT_NO_NAG` or `CI` is set or stdout/stderr is not a TTY, unless you pass `force: true`
(which still respects `SPONSORKIT_DISABLE`). It never signs in.

## Mock mode and testing

```php
$sk = new Sponsorkit(github: 'octocat', mock: 'active-monthly');
// presets: signed-out, none, active-monthly, one-time, cancelled, org
$sk = new Sponsorkit(github: 'octocat', mock: ['contributions' => [/* SPEC §5.1 items */]]);
```

`SPONSORKIT_MOCK=active-monthly` does the same without code changes. Mock mode touches neither the
network nor the disk; `signIn()` and `openCheckout()` complete immediately. `SPONSORKIT_DISABLE=1`
turns everything off (and beats mock mode).

## Local storage

One JSON file per target set (`<targets_hash>.json`) in:

- Linux: `$XDG_CONFIG_HOME/sponsorkit` (default `~/.config/sponsorkit`)
- macOS: `~/Library/Application Support/sponsorkit`
- Windows: `%APPDATA%\sponsorkit`

The directory is `0700` and files are `0600`; writes go through a temp file and a rename. Without a
per-user config directory (for example `HOME` unset under PHP-FPM) state is kept in memory. On web
servers, pass your own `storage` (a database row, a cache) or use `Server::verifySession()`.

## Development

```sh
composer install
vendor/bin/phpunit --testsuite unit
vendor/bin/phpunit --testsuite conformance   # needs bun (https://bun.sh) for the fake server
```

The conformance suite runs every scenario in `sdks/conformance/scenarios.json` against the fake
server. `parallel` steps run in separate PHP processes, PHP's unit of concurrency.
