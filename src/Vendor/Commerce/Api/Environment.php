<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Api;

/**
 * The two environments a merchant has: live payments, and their sandbox for test payments.
 * Where each one is depends on the Stack; these helpers give the production stack's.
 */
final class Environment
{
    public const SANDBOX = 'sandbox';
    public const LIVE = 'live';
    public const ALL = [self::LIVE, self::SANDBOX];
    public static function isValid(string $environment): bool
    {
        return \in_array($environment, self::ALL, \true);
    }
    public static function baseUrl(string $environment): string
    {
        return Stack::production()->apiBaseUrl($environment);
    }
    public static function sdkUrl(string $environment): string
    {
        return Stack::production()->sdkUrl($environment);
    }
}
