<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Support;

/**
 * A per-key mutex across PHP processes (the return URL, the webhook and the reconciler can
 * all finalize the same order at once). WooCommerce uses MySQL GET_LOCK; Magento uses its
 * lock manager.
 */
interface Lock
{
    /**
     * Runs $fn while holding $key, and returns its result.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     *
     * @throws LockNotAcquired when the lock isn't free within $waitSeconds.
     */
    public function synchronized(string $key, int $waitSeconds, callable $fn);
}
