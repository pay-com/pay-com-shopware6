<?php

declare(strict_types=1);

namespace PayCom\Shopware\ApplePay;

use PayCom\Shopware\Vendor\Commerce\Api\HttpTransport;
use PayCom\Shopware\Config\Deployment;
use PayCom\Shopware\Config\Settings;
use PayCom\Shopware\Support\Logger;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Apple Pay's domain association file, as Pay.com's JS host of the sales channel's environment serves
 * it (js.pay.com in production): fetched at most daily, the last copy kept when Pay.com can't be
 * reached (asked again after ten minutes), and the copy shipped with the plugin without one.
 */
class DomainAssociation
{
    public const PATH = '/.well-known/apple-developer-merchantid-domain-association';

    private const FRESH_SECONDS = 86400;
    private const RETRY_SECONDS = 600;

    public function __construct(
        private readonly HttpTransport $transport,
        private readonly Deployment $deployment,
        private readonly Settings $settings,
        private readonly CacheItemPoolInterface $cache,
        private readonly Logger $logger,
    ) {
    }

    public function content(?string $salesChannelId): string
    {
        $environment = $this->settings->environment($salesChannelId);
        $item = $this->cache->getItem('pay_com_apple_pay_file_' . $this->deployment->stack()->name() . '_' . $environment);
        $kept = $item->isHit() && \is_array($item->get()) ? $item->get() : null;
        if (\is_array($kept) && (int) ($kept['next'] ?? 0) > time() && \is_string($kept['body'] ?? null)) {
            return $kept['body'];
        }
        $body = null;

        try {
            $response = $this->transport->send('GET', $this->deployment->jsHost($environment) . self::PATH, [], null, 10);
            if ($response->status === 200 && trim($response->body) !== '') {
                $body = $response->body;
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Could not fetch Apple Pay\'s domain file from Pay.com', ['error' => $e->getMessage()]);
        }
        $body ??= \is_array($kept) && \is_string($kept['body'] ?? null) ? $kept['body'] : null;
        $item->set(['body' => $body, 'next' => time() + ($body !== null && isset($response) && $response->body === $body ? self::FRESH_SECONDS : self::RETRY_SECONDS)]);
        $this->cache->save($item);

        return $body ?? (string) file_get_contents(\dirname(__DIR__) . '/Resources/apple-pay/apple-developer-merchantid-domain-association');
    }
}
