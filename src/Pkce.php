<?php

declare(strict_types=1);

namespace Sponsorkit;

/** PKCE helpers (PROTOCOL §2, RFC 7636 S256). */
final class Pkce
{
    private function __construct()
    {
    }

    /** Base64url without padding. */
    public static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** 32 random bytes, base64url-encoded: a 43-character code verifier. */
    public static function generateCodeVerifier(): string
    {
        return self::base64url(random_bytes(32));
    }

    /** `base64url(sha256(ascii(verifier)))` without padding. */
    public static function codeChallenge(string $verifier): string
    {
        return self::base64url(hash('sha256', $verifier, true));
    }
}
