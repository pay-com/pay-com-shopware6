<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Connect;

/**
 * Random values for one authorization round trip (RFC 7636, S256 only).
 */
final class Pkce
{
    /** A 43-character code verifier: 32 random bytes, base64url. */
    public static function verifier(): string
    {
        return self::base64url(random_bytes(32));
    }
    public static function challenge(string $verifier): string
    {
        return self::base64url(hash('sha256', $verifier, \true));
    }
    /** An unguessable state value, also used to find the pending connect on return. */
    public static function state(): string
    {
        return self::base64url(random_bytes(32));
    }
    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
