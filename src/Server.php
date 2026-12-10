<?php

declare(strict_types=1);

namespace Sponsorkit;

use Sponsorkit\Http\CurlTransport;
use Sponsorkit\Http\HttpTransport;
use Sponsorkit\Http\TransportException;
use Sponsorkit\Internal\Util;

/**
 * Backend verification (SPEC §6.4): check a supporter's session token without any key.
 *
 * Your frontend or CLI sends its Sponsorkit session token (`sks_…`) to your backend, which calls
 * {@see verifySession()}. The token is sealed by Sponsorkit, so it cannot be forged; the helper
 * also checks that the session is bound to *your* target set. Nothing is stored.
 *
 * ```php
 * use Sponsorkit\Server;
 *
 * $fc = Server::verifySession($token, ['github' => 'octocat']);
 * if ($fc->active() !== []) {
 *     unlockProFeatures();
 * }
 * ```
 */
final class Server
{
    private function __construct()
    {
    }

    /**
     * Verify a session token and return the supporter's live contributions.
     *
     * Calls `GET /api/v1/contributions` with the token and checks that the session's target set
     * equals `$targets` (after normalization). Touches no local storage.
     *
     * @param array<array-key, mixed>|string $targets `['github' => ..., 'openCollective' => ...]`, a
     *     target param such as `"github:octocat"`, or a list of target strings.
     * @param int|float $requestTimeout Seconds (default 30; 0 disables it). A timeout is a `network_error`.
     *
     * @throws SponsorkitError `session_invalid` (rejected or malformed token), `targets_mismatch`
     *     (bound to other targets), `invalid_config` (bad `$targets` or options) or `network_error`
     *     (API unreachable, 5xx, 429 or an unexpected response; `retryAfter` carries the API's
     *     `Retry-After` in seconds when it sent one).
     */
    public static function verifySession(
        string $token,
        array|string $targets,
        string $apiBaseUrl = Util::DEFAULT_API_BASE_URL,
        int|float $requestTimeout = Util::DEFAULT_REQUEST_TIMEOUT,
        ?HttpTransport $transport = null,
    ): ContributionResult {
        $expected = Target::param(Target::coerce($targets));
        $base = Util::normalizeBaseUrl($apiBaseUrl, 'apiBaseUrl');
        $timeout = Util::seconds($requestTimeout, 'requestTimeout', true);
        $token = trim($token);
        if ($token === '') {
            throw new SponsorkitError(SponsorkitError::SESSION_INVALID, 'No session token was given');
        }
        if (!Util::isSessionToken($token)) {
            throw new SponsorkitError(SponsorkitError::SESSION_INVALID, 'The session token is malformed');
        }
        try {
            $response = ($transport ?? new CurlTransport())->send(
                'GET',
                "{$base}/api/v1/contributions",
                [
                    'Authorization' => "Bearer {$token}",
                    'Accept' => 'application/json',
                    'User-Agent' => 'sponsorkit-php/' . Sponsorkit::VERSION,
                ],
                null,
                $timeout,
            );
        } catch (TransportException $e) {
            throw new SponsorkitError(SponsorkitError::NETWORK_ERROR, 'Could not reach the Sponsorkit API: ' . $e->getMessage(), previous: $e);
        }
        $requestId = $response->header('sponsorkit-request-id');
        $body = $response->json();
        if ($response->status === 401 || Util::problemCode($body) === 'session_invalid') {
            throw new SponsorkitError(SponsorkitError::SESSION_INVALID, 'The session token is invalid or expired', $requestId);
        }
        if ($response->status !== 200) {
            throw Sponsorkit::unexpectedResponse($response, 'Could not verify the session', $body);
        }
        try {
            $result = ContributionResult::fromArray($body);
        } catch (\UnexpectedValueException $e) {
            throw new SponsorkitError(SponsorkitError::NETWORK_ERROR, 'Malformed API response: ' . $e->getMessage(), $requestId, previous: $e);
        }
        $actual = implode(',', $result->targets);
        if ($actual !== $expected) {
            throw new SponsorkitError(
                SponsorkitError::TARGETS_MISMATCH,
                "The session is bound to \"{$actual}\", expected \"{$expected}\"",
                $requestId,
            );
        }
        return $result;
    }
}
