<?php

declare(strict_types=1);

namespace PayCom\Shopware\Checkout;

use PayCom\Shopware\Vendor\Commerce\Api\Environment;
use PayCom\Shopware\Vendor\Commerce\Checkout\AccountMethods;
use PayCom\Shopware\Vendor\Commerce\Checkout\PaymentMethods;
use PayCom\Shopware\Api\ClientFactory;
use PayCom\Shopware\Config\Credentials;
use PayCom\Shopware\Config\Deployment;
use PayCom\Shopware\Config\Settings;
use PayCom\Shopware\Installer\PaymentMethodInstaller;
use PayCom\Shopware\Support\Logger;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Which payment methods the merchant's Pay.com account offers (commerce-core's AccountMethods), per stack
 * and environment, kept per scope as the keys are (SystemConfigMethodsStore): all sales channels, or
 * a sales channel that connected on its own.
 *
 * Read after Connect, after a key is saved, daily (pay_com.refresh_methods) and from the settings
 * page's Refresh; a failed read keeps the list it had. Disconnecting an environment forgets its list.
 * After each, sync() gives each method its Shopware payment method (PaymentMethodInstaller): the
 * union of every scope's methods, since a payment method belongs to the whole shop; which of them a
 * sales channel's checkout shows is PaymentOptions'.
 */
class AccountMethodLists
{
    /** @var array<string, AccountMethods> */
    private array $cores = [];

    /**
     * @param EntityRepository<SalesChannelCollection> $salesChannelRepository
     */
    public function __construct(
        private readonly SystemConfigService $systemConfig,
        private readonly Credentials $credentials,
        private readonly ClientFactory $clients,
        private readonly Settings $settings,
        private readonly Deployment $deployment,
        private readonly PaymentMethodInstaller $installer,
        private readonly EntityRepository $salesChannelRepository,
        private readonly Logger $logger,
    ) {
    }

    /** The rules over one scope's state. */
    public function of(?string $scope): AccountMethods
    {
        return $this->cores[$scope ?? ''] ??= new AccountMethods(new SystemConfigMethodsStore($this->systemConfig, $scope), $this->deployment->stack(), $this->logger);
    }

    /** The scope whose list applies to a sales channel's environment: the one whose key it pays with. */
    public function scopeFor(string $environment, ?string $salesChannelId): ?string
    {
        return $this->credentials->effectiveScope($environment, $salesChannelId);
    }

    /** Whether a method's own payment method may show in a sales channel's checkout now. */
    public function isOffered(?string $salesChannelId, string $type): bool
    {
        $environment = $this->settings->environment($salesChannelId);

        return $this->of($this->scopeFor($environment, $salesChannelId))->isOffered($environment, $type);
    }

    /**
     * Read an environment's list with the key a scope uses (its own, or all sales channels' it
     * inherits), then sync the payment methods.
     *
     * @return bool whether it was read
     */
    public function refresh(string $environment, ?string $scope, Context $context): bool
    {
        $read = $this->read($environment, $scope);
        $this->sync($context);

        return $read;
    }

    /**
     * Both environments' lists of a scope, each with its key.
     *
     * @return array<string, bool> environment => whether it was read (only those with a key)
     */
    public function refreshScope(?string $scope, Context $context): array
    {
        $read = [];
        foreach (Environment::ALL as $environment) {
            if ($this->credentials->get($environment, Credentials::API_KEY, $scope) !== '') {
                $read[$environment] = $this->read($environment, $scope);
            }
        }
        $this->sync($context);

        return $read;
    }

    /** The daily refresh: every scope that has a key of its own, each environment. */
    public function refreshAll(Context $context): void
    {
        foreach ($this->scopes($context) as $scope) {
            foreach (Environment::ALL as $environment) {
                if ($this->credentials->hasOwn($environment, $scope) && $this->credentials->get($environment, Credentials::API_KEY, $scope) !== '') {
                    $this->read($environment, $scope);
                }
            }
        }
        $this->sync($context);
    }

    /** A scope's environment was disconnected: its list goes (its methods stay known). */
    public function forget(string $environment, ?string $scope, Context $context): void
    {
        $this->of($scope)->forget($environment);
        $this->sync($context);
    }

    /**
     * Give every method any scope has listed its payment method, and deactivate those no list
     * offers now.
     *
     * @return array{created: list<string>, dropped: list<string>, back: list<string>}
     */
    public function sync(Context $context): array
    {
        $known = [];
        $offered = [];
        foreach ($this->scopes($context) as $scope) {
            $lists = $this->of($scope);
            $known = array_merge($known, $lists->known());
            foreach (Environment::ALL as $environment) {
                $offered = array_merge($offered, $lists->offered($environment));
            }
        }

        return $this->installer->sync(
            PaymentMethods::optionTypes(array_merge(PaymentMethods::WALLETS, $known)),
            PaymentMethods::optionTypes(array_merge(PaymentMethods::WALLETS, $offered)),
            $context
        );
    }

    /**
     * What the settings page's "Your payment methods" card shows for a scope: each environment's
     * list as the scope uses it, when it was read and why the last read failed. Never a key.
     *
     * @return array<string, array<string, mixed>>
     */
    public function status(?string $scope): array
    {
        $status = [];
        foreach (Environment::ALL as $environment) {
            $effective = $this->scopeFor($environment, $scope);
            $lists = $this->of($effective);
            $types = $lists->types($environment);
            $status[$environment] = [
                'hasKey' => $this->credentials->get($environment, Credentials::API_KEY, $scope) !== '',
                'inherited' => $scope !== null && $effective === null,
                'types' => $types === null ? null : array_map(static fn (string $type): array => ['type' => $type, 'name' => PaymentMethods::name($type)], $types),
                'readAt' => $lists->readAt($environment),
                'error' => $lists->lastError($environment),
            ];
        }

        return $status;
    }

    private function read(string $environment, ?string $scope): bool
    {
        $scope = $this->scopeFor($environment, $scope);
        $key = $this->credentials->get($environment, Credentials::API_KEY, $scope);
        if ($key === '') {
            return false;
        }

        return $this->of($scope)->refresh($environment, $this->clients->forKey($key, $environment));
    }

    /**
     * All sales channels, then each sales channel.
     *
     * @return list<string|null>
     */
    public function scopes(Context $context): array
    {
        $ids = array_values(array_filter($this->salesChannelRepository->searchIds(new Criteria(), $context)->getIds(), 'is_string'));

        return [null, ...$ids];
    }
}
