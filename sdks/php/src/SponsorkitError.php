<?php

declare(strict_types=1);

namespace Sponsorkit;

/**
 * The single exception type thrown by Sponsorkit (PROTOCOL §7, "SDK error codes").
 *
 * Like {@see \PDOException}, {@see getCode()} returns a stable string code (one of the class
 * constants below) instead of an integer. {@see errorCode()} returns the same value with a `string`
 * return type.
 *
 * ```php
 * try {
 *     $sk->signIn();
 * } catch (SponsorkitError $e) {
 *     if ($e->errorCode() === SponsorkitError::ACCESS_DENIED) {
 *         echo "Sign-in was declined at the provider.\n";
 *     } elseif ($e->errorCode() === SponsorkitError::NETWORK_ERROR && $e->retryAfter !== null) {
 *         printf("Try again in %d s.\n", $e->retryAfter);
 *     }
 * }
 * ```
 *
 * `getFinancialContribution()` never throws for network or server problems.
 */
final class SponsorkitError extends \RuntimeException
{
    /** No targets, a malformed target, an invalid option, an unknown mock preset, an unwritable storage directory, or (dev-time check) a target that does not exist. */
    public const INVALID_CONFIG = 'invalid_config';
    /** `SPONSORKIT_DISABLE` is set; thrown by sign-in and checkout. */
    public const DISABLED = 'disabled';
    /** Browser SDKs only; never thrown by the PHP SDK. */
    public const POPUP_BLOCKED = 'popup_blocked';
    /** The supporter declined at the provider (delivered to the loopback callback). */
    public const ACCESS_DENIED = 'access_denied';
    /** The sign-in state expired or was invalid (delivered to the loopback callback). */
    public const INVALID_STATE = 'invalid_state';
    /** The provider failed during sign-in (delivered to the loopback callback). */
    public const PROVIDER_ERROR = 'provider_error';
    /** The API rejected the code exchange (`400 invalid_code`). */
    public const INVALID_CODE = 'invalid_code';
    /** Sign-in was cancelled through its {@see Cancellation}, or no code was entered at the paste-back prompt. */
    public const CANCELLED = 'cancelled';
    /** Sign-in did not complete within `signInTimeout` (300 s by default) or the per-call timeout. */
    public const TIMEOUT = 'timeout';
    /** Sign-in or {@see Server::verifySession()} could not reach the API, or it answered 5xx, 429 or something unexpected. */
    public const NETWORK_ERROR = 'network_error';
    /** Only from {@see Server::verifySession()}: the token was rejected or is malformed. */
    public const SESSION_INVALID = 'session_invalid';
    /** Only from {@see Server::verifySession()}: the session is bound to other targets. */
    public const TARGETS_MISMATCH = 'targets_mismatch';

    /** Every value {@see errorCode()} can take. */
    public const CODES = [
        self::INVALID_CONFIG,
        self::DISABLED,
        self::POPUP_BLOCKED,
        self::ACCESS_DENIED,
        self::INVALID_STATE,
        self::PROVIDER_ERROR,
        self::INVALID_CODE,
        self::CANCELLED,
        self::TIMEOUT,
        self::NETWORK_ERROR,
        self::SESSION_INVALID,
        self::TARGETS_MISMATCH,
    ];

    /**
     * @param string $errorCode One of the class constants.
     * @param string|null $message Human-readable message (defaults to the code).
     * @param string|null $requestId The `Sponsorkit-Request-Id` of the failed API response, when there was one.
     * @param float|null $retryAfter `network_error` only: seconds from the API's `Retry-After` header, when it sent one.
     */
    public function __construct(
        string $errorCode,
        ?string $message = null,
        public readonly ?string $requestId = null,
        public readonly ?float $retryAfter = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message ?? $errorCode, 0, $previous);
        // Exception::$code is untyped; like PDOException, Sponsorkit stores its string code there so
        // that getCode() returns it.
        $this->code = $errorCode;
    }

    /** The stable, machine-readable error code (one of {@see CODES}). */
    public function errorCode(): string
    {
        return (string) $this->code;
    }
}
