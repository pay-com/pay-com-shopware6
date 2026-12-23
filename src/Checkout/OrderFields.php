<?php

declare(strict_types=1);

namespace PayCom\Shopware\Checkout;

use PayCom\Shopware\Config\Settings;
use PayCom\Shopware\Entity\OrderLink\OrderLinkEntity;
use PayCom\Shopware\Order\OrderReader;
use PayCom\Shopware\PayDotComPayments;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Checkout\Order\OrderEntity;

/**
 * What a session is PATCHed with when it is tied to an order: the exact total in the order's
 * currency's own minor units, the reference (prefix + order number), metadata.order_id, and the
 * billing details and shipping Pay.com uses for risk checks.
 */
class OrderFields
{
    public function __construct(private readonly Settings $settings)
    {
    }

    /**
     * An order keeps the reference its first payment was made with, also when the merchant changes the
     * prefix later: a late payment on an earlier session or renewal try is found by it.
     */
    public function reference(OrderEntity $order, ?OrderLinkEntity $link): string
    {
        $known = (string) $link?->getReference();

        return $known !== '' ? $known : $this->settings->referencePrefix($order->getSalesChannelId()) . (string) $order->getOrderNumber();
    }

    /**
     * @return array<string, mixed>
     */
    public function forOrder(OrderEntity $order, ?OrderLinkEntity $link): array
    {
        $number = (string) $order->getOrderNumber();

        return array_merge([
            'amount' => OrderReader::amount($order),
            'currency' => OrderReader::currency($order),
            'reference' => $this->reference($order, $link),
            'description' => \sprintf('Order %s', $number),
            'metadata' => [
                'order_id' => $order->getId(),
                'order_number' => $number,
                'source' => 'shopware',
                'sales_channel_id' => $order->getSalesChannelId(),
                'plugin_version' => PayDotComPayments::VERSION,
            ],
        ], self::customerDetails($order));
    }

    /**
     * @return array<string, mixed>
     */
    public static function customerDetails(OrderEntity $order): array
    {
        $details = [];
        $billing = $order->getBillingAddress();
        $billingDetails = array_filter([
            'name' => self::name($billing),
            'email' => (string) $order->getOrderCustomer()?->getEmail(),
            'phone' => (string) $billing?->getPhoneNumber(),
            'address' => self::address($billing),
        ]);
        if ($billingDetails !== []) {
            $details['billing_details'] = $billingDetails;
        }
        $delivery = $order->getDeliveries()?->first();
        $shipping = $delivery?->getShippingOrderAddress();
        if ($shipping !== null) {
            $details['shipping'] = array_filter([
                'name' => self::name($shipping),
                'phone' => (string) $shipping->getPhoneNumber(),
                'address' => self::address($shipping),
            ]);
        }

        return $details;
    }

    private static function name(?OrderAddressEntity $address): string
    {
        return $address === null ? '' : trim($address->getFirstName() . ' ' . $address->getLastName());
    }

    /**
     * @return array<string, string>
     */
    private static function address(?OrderAddressEntity $address): array
    {
        if ($address === null) {
            return [];
        }
        $state = (string) $address->getCountryState()?->getShortCode();
        if (str_contains($state, '-')) {
            // Shopware names states by ISO 3166-2 ("US-CA"): the state's own code.
            $state = substr($state, (int) strpos($state, '-') + 1);
        }

        return array_filter([
            'line1' => (string) $address->getStreet(),
            'line2' => trim((string) $address->getAdditionalAddressLine1() . ' ' . (string) $address->getAdditionalAddressLine2()),
            'city' => (string) $address->getCity(),
            'state' => $state,
            'country' => (string) $address->getCountry()?->getIso(),
            'postal_code' => (string) $address->getZipcode(),
        ], static fn (string $value): bool => $value !== '');
    }
}
