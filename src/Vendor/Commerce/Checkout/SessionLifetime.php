<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Checkout;

/**
 * How long a session can take a payment. Pay.com's own default is 60 minutes, which a shopper who
 * leaves the checkout open outlives; the Client asks for a day. A plugin that keeps a session (in the
 * shopper's session, on the order) stores when it was created and makes a new one once it is too old.
 */
final class SessionLifetime
{
    /** Sent as a new session's `duration` and a refresh's `expiry`. */
    public const MINUTES = 1440;
    /** An hour less, so a shopper who opens the page has at least that long to pay. */
    public const REUSE_SECONDS = 82800;
    /**
     * Whether a kept session can still be shown.
     *
     * @param int|null $createdAt Unix time it was created or last refreshed; null when it isn't known.
     */
    public static function isFresh(?int $createdAt, ?int $now = null): bool
    {
        $now = $now ?? time();
        return $createdAt !== null && $createdAt <= $now + 300 && $now - $createdAt < self::REUSE_SECONDS;
    }
}
