<?php

declare(strict_types=1);

namespace PayCom\Shopware\Checkout;

use PayCom\Shopware\Vendor\Commerce\Checkout\PaymentMethods;
use PayCom\Shopware\Config\Settings;
use PayCom\Shopware\Installer\PaymentMethodInstaller;
use Shopware\Core\Checkout\Payment\PaymentMethodCollection;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Framework\Context;

/**
 * Which of Pay.com's Shopware payment methods a sales channel's checkout shows: the main one (the
 * card, or everything with the drop-in or the "one option" layout) always; with card fields and
 * "Each payment method is its own option", each method's own while the account's list offers it
 * (the wallets' while "Offer Apple Pay and Google Pay as payment methods" is on), and "Other
 * payment methods". The cart's session then decides in the browser which of those show.
 */
class PaymentOptions
{
    public function __construct(
        private readonly Settings $settings,
        private readonly AccountMethodLists $lists,
        private readonly PaymentMethodInstaller $installer,
    ) {
    }

    /** Whether the checkout of a sales channel shows the payment method of a type. */
    public function shows(string $type, ?string $salesChannelId): bool
    {
        if ($type === PaymentMethods::CARD) {
            return true;
        }
        if (!$this->settings->separateMethods($salesChannelId)) {
            return false;
        }
        if (PaymentMethods::isWallet($type) && !$this->settings->walletsInList($salesChannelId)) {
            return false;
        }

        return $type === PaymentMethods::OTHER || $this->lists->isOffered($salesChannelId, $type);
    }

    /** A page's payment methods without Pay.com's that the sales channel's checkout doesn't show. */
    public function filter(PaymentMethodCollection $methods, ?string $salesChannelId): PaymentMethodCollection
    {
        return $methods->filter(function (PaymentMethodEntity $method) use ($salesChannelId): bool {
            $type = PaymentMethodInstaller::typeOfMethod($method);

            return $type === null || $this->shows($type, $salesChannelId);
        });
    }

    /**
     * Pay.com's options of a sales channel's checkout, by type, outside the confirm page (the pay
     * page of an order): every active method's own that the checkout shows, and "other".
     *
     * @return array<string, string> payment method id => type
     */
    public function shown(string $salesChannelId, Context $context): array
    {
        $shown = [];
        foreach ($this->installer->byType($context) as $type => $method) {
            if ($method->getActive() && $this->shows($type, $salesChannelId)) {
                $shown[$method->getId()] = $type;
            }
        }

        return $shown;
    }

    /**
     * Pay.com's payment methods among a page's, by id, with the type each pays.
     *
     * @return array<string, string> payment method id => type
     */
    public static function types(PaymentMethodCollection $methods): array
    {
        $types = [];
        foreach ($methods as $method) {
            $type = PaymentMethodInstaller::typeOfMethod($method);
            if ($type !== null) {
                $types[$method->getId()] = $type;
            }
        }

        return $types;
    }
}
