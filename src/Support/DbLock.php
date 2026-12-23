<?php

declare(strict_types=1);

namespace PayCom\Shopware\Support;

use PayCom\Shopware\Vendor\Commerce\Support\Lock;
use PayCom\Shopware\Vendor\Commerce\Support\LockNotAcquired;
use Symfony\Component\Lock\LockFactory;

/**
 * commerce-core's per-order lock on Symfony Lock with a database store (the pay_com_lock table, made by
 * the plugin's migration), so the return URL, the webhook worker and the scheduled reconciler
 * serialize across PHP processes and servers that share the database. Each lock expires after a
 * minute in case its process dies.
 */
class DbLock implements Lock
{
    private const TTL_SECONDS = 60.0;

    /** @var \Closure(int): void */
    private \Closure $sleep;

    public function __construct(private readonly LockFactory $factory, ?\Closure $sleep = null)
    {
        $this->sleep = $sleep ?? static function (int $microseconds): void {
            usleep($microseconds);
        };
    }

    public function synchronized(string $key, int $waitSeconds, callable $fn)
    {
        $lock = $this->factory->createLock($key, self::TTL_SECONDS, false);
        $deadline = microtime(true) + max(0, $waitSeconds);
        // The database store can't block: try, then wait a little, until the deadline.
        while (!$lock->acquire(false)) {
            if (microtime(true) >= $deadline) {
                throw new LockNotAcquired(\sprintf('The Pay.com lock "%s" is busy.', $key));
            }
            ($this->sleep)(100000 + random_int(0, 50000));
        }

        try {
            return $fn();
        } finally {
            $lock->release();
        }
    }
}
