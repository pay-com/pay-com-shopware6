<?php

declare(strict_types=1);

namespace PayCom\Shopware\Config;

use PayCom\Shopware\Vendor\Commerce\Api\Environment;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * The merchant's settings (src/Resources/config/config.xml, domain PayDotComPayments.config), for all
 * sales channels or one, as Shopware's own settings page shows them.
 */
class Settings
{
    public const DOMAIN = 'PayDotComPayments.config.';

    public const FORM_DROP_IN = 'dropin';
    public const FORM_FIELDS = 'fields';

    /** Each Pay.com payment method a Shopware payment method of its own. */
    public const LAYOUT_SEPARATE = 'separate';
    /** One Shopware payment method, with Pay.com's methods listed inside it. */
    public const LAYOUT_LIST = 'list';

    public const SAVE_OFF = 'off';
    public const SAVE_OPTIONAL = 'optional';
    public const SAVE_REQUIRED = 'required';

    public function __construct(private readonly SystemConfigService $systemConfig)
    {
    }

    /** The environment orders of this sales channel are paid in. Sandbox until the merchant switches. */
    public function environment(?string $salesChannelId): string
    {
        $value = $this->systemConfig->get(self::DOMAIN . 'sandboxMode', $salesChannelId);

        return $value === false ? Environment::LIVE : Environment::SANDBOX;
    }

    public function captureAutomatically(?string $salesChannelId): bool
    {
        return $this->systemConfig->getString(self::DOMAIN . 'captureMode', $salesChannelId) !== 'manual';
    }

    /** Authorize only: capture the hold when the order's delivery is shipped. */
    public function captureOnDelivery(?string $salesChannelId): bool
    {
        return !$this->captureAutomatically($salesChannelId)
            && $this->systemConfig->getBool(self::DOMAIN . 'captureOnDelivery', $salesChannelId);
    }

    /**
     * Card fields with the shop's own list of methods (the default), or Pay.com's drop-in. On an SDK
     * without secure fields the checkout shows the drop-in either way.
     */
    public function paymentForm(?string $salesChannelId): string
    {
        return $this->systemConfig->getString(self::DOMAIN . 'paymentForm', $salesChannelId) === self::FORM_DROP_IN
            ? self::FORM_DROP_IN
            : self::FORM_FIELDS;
    }

    /**
     * With card fields: Apple Pay and Google Pay are payment methods of the checkout (rows of the
     * list, or options of their own), and the picked one's button pays instead of "Submit order".
     */
    public function walletsInList(?string $salesChannelId): bool
    {
        return $this->paymentForm($salesChannelId) === self::FORM_FIELDS && $this->enabled('walletsInList', $salesChannelId);
    }

    /**
     * "Payment methods at checkout": each Pay.com method a Shopware payment method of its own (the
     * default), or one with the methods listed inside it. Only with card fields: the drop-in has its
     * own list.
     */
    public function separateMethods(?string $salesChannelId): bool
    {
        return $this->paymentForm($salesChannelId) === self::FORM_FIELDS
            && $this->systemConfig->getString(self::DOMAIN . 'methodsLayout', $salesChannelId) !== self::LAYOUT_LIST;
    }

    public function savedCards(?string $salesChannelId): bool
    {
        return $this->enabled('savedCards', $salesChannelId);
    }

    /**
     * Whether a checkout session may save the card: only for a customer with an account, and only
     * with the drop-in, whose "save card" checkbox asks. Card fields have no checkbox, so their
     * sessions never save a card without asking.
     */
    public function saveMode(?string $salesChannelId, bool $registeredCustomer): string
    {
        if (!$registeredCustomer || !$this->savedCards($salesChannelId) || $this->paymentForm($salesChannelId) !== self::FORM_DROP_IN) {
            return self::SAVE_OFF;
        }

        return self::SAVE_OPTIONAL;
    }

    /** @param string $place 'product', 'cart', 'offCanvas' or 'checkout' (config.xml's expressProduct, expressCart, expressOffCanvas, expressCheckout) */
    public function express(string $place, ?string $salesChannelId): bool
    {
        return $this->enabled('express' . ucfirst($place), $salesChannelId);
    }

    /** Put before the order number in the session's reference, for accounts several shops share. */
    public function referencePrefix(?string $salesChannelId): string
    {
        return trim($this->systemConfig->getString(self::DOMAIN . 'referencePrefix', $salesChannelId));
    }

    public function debug(?string $salesChannelId = null): bool
    {
        return $this->systemConfig->getBool(self::DOMAIN . 'debug', $salesChannelId);
    }

    /** On unless the merchant switched it off (config.xml's defaults only apply once saved). */
    private function enabled(string $field, ?string $salesChannelId): bool
    {
        return $this->systemConfig->get(self::DOMAIN . $field, $salesChannelId) !== false;
    }
}
