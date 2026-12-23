<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Checkout;

/**
 * Where a platform keeps AccountMethods' state: one value for the whole shop (a WordPress
 * option, a Magento flag, a PrestaShop configuration value, Shopware's system config…). The
 * state is a plain array of strings and integers, safe to store as JSON. It is read on every
 * request that builds the checkout's payment options, so keep it somewhere cheap to read.
 */
interface AccountMethodsStore
{
    /**
     * The state last saved, or [] when there is none.
     *
     * @return array<string, mixed>
     */
    public function load(): array;
    /**
     * @param array<string, mixed> $state
     */
    public function save(array $state): void;
}
