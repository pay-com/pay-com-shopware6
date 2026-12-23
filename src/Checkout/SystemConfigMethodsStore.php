<?php

declare(strict_types=1);

namespace PayCom\Shopware\Checkout;

use PayCom\Shopware\Vendor\Commerce\Checkout\AccountMethodsStore;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * commerce-core's AccountMethods state for one scope (all sales channels, or one), in Shopware's system
 * config next to the keys (`PayDotComPayments.accountMethods`), so it is scoped as they are: the
 * list of a sales channel that connected on its own is that connection's, any other sales channel
 * uses all sales channels' list, as it uses their key.
 *
 * System config because the checkout reads it on every confirm page: Shopware loads a sales
 * channel's whole config in one cached read. The value carries its scope, as the keys' records do,
 * so an inherited value is never taken for a sales channel's own.
 */
final class SystemConfigMethodsStore implements AccountMethodsStore
{
    public const KEY = 'PayDotComPayments.accountMethods';

    public function __construct(private readonly SystemConfigService $systemConfig, private readonly ?string $scope)
    {
    }

    public function load(): array
    {
        $value = $this->systemConfig->get(self::KEY, $this->scope);
        if (!\is_array($value) || ($value['scope'] ?? null) !== $this->scope) {
            return [];
        }
        unset($value['scope']);

        return $value;
    }

    public function save(array $state): void
    {
        $this->systemConfig->set(self::KEY, ['scope' => $this->scope] + $state, $this->scope);
    }
}
