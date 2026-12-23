<?php

declare(strict_types=1);

namespace PayCom\Shopware\Api;

use PayCom\Shopware\Vendor\Commerce\Api\Client;
use PayCom\Shopware\Vendor\Commerce\Api\Environment;
use PayCom\Shopware\Vendor\Commerce\Api\HttpTransport;
use PayCom\Shopware\Vendor\Commerce\Api\NoKeyReason;
use PayCom\Shopware\Vendor\Commerce\Connect\ConnectClient;
use PayCom\Shopware\Config\Credentials;
use PayCom\Shopware\Config\Deployment;
use PayCom\Shopware\Config\Settings;
use PayCom\Shopware\PayDotComPayments;
use Shopware\Core\Kernel;

/**
 * API clients for a sales channel's active environment, an environment named by an order's link, or a
 * key being checked; and the Connect client. A key is only ever sent to its own stack's API.
 */
class ClientFactory
{
    public function __construct(
        private readonly HttpTransport $transport,
        private readonly Credentials $credentials,
        private readonly Settings $settings,
        private readonly Deployment $deployment,
        private readonly string $shopwareVersion = Kernel::SHOPWARE_FALLBACK_VERSION,
    ) {
    }

    /** The environment this sales channel pays in now, with its key. */
    public function forSalesChannel(?string $salesChannelId): Client
    {
        return $this->forEnvironment($this->settings->environment($salesChannelId), $salesChannelId);
    }

    /** Whether the sales channel's active environment has a key. */
    public function available(?string $salesChannelId): bool
    {
        return $this->credentials->get($this->settings->environment($salesChannelId), Credentials::API_KEY, $salesChannelId) !== '';
    }

    /**
     * Why a sales channel (or all) can't take payments for want of a key, as commerce-core's NoKeyReason
     * names it (not connected; only the other environment connected), or null when it can. The
     * checkout leaves Pay.com out then; the settings page says why.
     */
    public function noKeyReason(?string $salesChannelId): ?string
    {
        return NoKeyReason::of(
            $this->settings->environment($salesChannelId),
            $this->credentials->get(Environment::SANDBOX, Credentials::API_KEY, $salesChannelId) !== '',
            $this->credentials->get(Environment::LIVE, Credentials::API_KEY, $salesChannelId) !== ''
        );
    }

    public function forEnvironment(string $environment, ?string $salesChannelId): Client
    {
        $key = $this->credentials->get($environment, Credentials::API_KEY, $salesChannelId);
        if ($key === '') {
            throw new MissingKey($environment);
        }

        return $this->forKey($key, $environment);
    }

    public function forKey(string $apiKey, string $environment): Client
    {
        return new Client($this->transport, $apiKey, $this->deployment->stack()->apiBaseUrl($environment), $this->userAgent());
    }

    public function connect(): ConnectClient
    {
        return new ConnectClient($this->transport, $this->deployment->connectEndpoints(), $this->deployment->stack(), $this->userAgent());
    }

    public function transport(): HttpTransport
    {
        return $this->transport;
    }

    public function userAgent(): string
    {
        return \sprintf('pay-com-shopware6/%s Shopware/%s PHP/%s', PayDotComPayments::VERSION, $this->shopwareVersion, \PHP_VERSION);
    }
}
