<?php

declare(strict_types=1);

namespace PayCom\Shopware\Support;

use Psr\Cache\CacheItemPoolInterface;

/**
 * At most 20 new Pay.com sessions (payment or setup) per 15 minutes per shopper: their customer id,
 * or their context token before they have one, kept as a hash. Never per address: an office, a school
 * or a shop behind a proxy whose address Shopware doesn't trust would share one limit.
 */
class RateLimit
{
    public const LIMIT = 20;
    public const WINDOW_SECONDS = 900;

    public function __construct(
        private readonly CacheItemPoolInterface $cache,
        private readonly string $secret,
    ) {
    }

    /**
     * @param string $shopper the customer id or context token; empty where no shopper is involved
     *
     * @throws TooManySessions
     */
    public function hit(string $shopper): void
    {
        if ($shopper === '') {
            return;
        }
        $window = intdiv(time(), self::WINDOW_SECONDS);
        $item = $this->cache->getItem('pay_com_sessions_' . hash_hmac('sha256', $shopper . '|' . $window, $this->secret));
        $count = $item->isHit() && \is_int($item->get()) ? $item->get() : 0;
        if ($count >= self::LIMIT) {
            throw new TooManySessions();
        }
        $item->set($count + 1);
        $item->expiresAfter(self::WINDOW_SECONDS);
        $this->cache->save($item);
    }
}
