<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Api;

/**
 * Why a shop can't take payments for want of a key, for its settings page. With one
 * environment connected and the sandbox-mode setting picking the other, "Connect Pay.com first"
 * would be wrong: the shop is connected. The reason names the environment that has no key, and
 * the two ways out.
 */
final class NoKeyReason
{
    /** Neither environment has a key. */
    public const NOT_CONNECTED = 'not_connected';
    /** Sandbox mode is on, and only the production workspace is connected. */
    public const NO_SANDBOX_KEY = 'no_sandbox_key';
    /** Sandbox mode is off, and only the sandbox is connected. */
    public const NO_LIVE_KEY = 'no_live_key';
    private const MESSAGES = [self::NOT_CONNECTED => 'Connect Pay.com first.', self::NO_SANDBOX_KEY => 'Sandbox mode is on, but only your production workspace is connected. Connect again and pick a sandbox, or turn off Sandbox mode.', self::NO_LIVE_KEY => 'Sandbox mode is off, but only your sandbox is connected. Connect again and pick your production workspace, or turn on Sandbox mode.'];
    /**
     * The reason, or null when the active environment has a key.
     *
     * @param string $active the environment the shop's settings pick (Environment::SANDBOX or LIVE)
     */
    public static function of(string $active, bool $sandboxHasKey, bool $liveHasKey): ?string
    {
        $sandbox = $active === Environment::SANDBOX;
        if ($sandbox ? $sandboxHasKey : $liveHasKey) {
            return null;
        }
        if ($sandbox ? !$liveHasKey : !$sandboxHasKey) {
            return self::NOT_CONNECTED;
        }
        return $sandbox ? self::NO_SANDBOX_KEY : self::NO_LIVE_KEY;
    }
    /** A reason in English; platforms with translations map the constants to their own text. */
    public static function message(string $reason): string
    {
        return self::MESSAGES[$reason] ?? self::MESSAGES[self::NOT_CONNECTED];
    }
}
