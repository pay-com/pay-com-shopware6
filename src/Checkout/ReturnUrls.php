<?php

declare(strict_types=1);

namespace PayCom\Shopware\Checkout;

use PayCom\Shopware\Config\Settings;
use PayCom\Shopware\PayDotComPayments;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * Where the shopper lands after paying: the storefront's return route with a random one-time token
 * (the order keeps only its hash), or the headless storefront's own page (setting *Headless return
 * page*) with the same token, which asks the Store API for the order's status.
 */
class ReturnUrls
{
    public function __construct(
        private readonly RouterInterface $router,
        private readonly SystemConfigService $systemConfig,
    ) {
    }

    public static function newToken(): string
    {
        return bin2hex(random_bytes(20));
    }

    public function build(string $token, ?string $salesChannelId, bool $headless = false): string
    {
        $page = trim($this->systemConfig->getString(Settings::DOMAIN . 'headlessReturnUrl', $salesChannelId));
        if (($headless || !PayDotComPayments::hasStorefront()) && $page !== '') {
            return $page . (str_contains($page, '?') ? '&' : '?') . 't=' . rawurlencode($token);
        }
        if (!PayDotComPayments::hasStorefront()) {
            throw new \RuntimeException('Set a headless return page for Pay.com: this shop has no storefront.');
        }

        return $this->router->generate('frontend.pay-com.checkout.return', ['t' => $token], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
