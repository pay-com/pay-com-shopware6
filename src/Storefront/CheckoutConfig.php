<?php

declare(strict_types=1);

namespace PayCom\Shopware\Storefront;

use PayCom\Shopware\Vendor\Commerce\Checkout\PaymentMethods;
use PayCom\Shopware\Checkout\SessionService;
use PayCom\Shopware\Config\Deployment;
use PayCom\Shopware\Config\Settings;
use PayCom\Shopware\SavedCards\SavedCards;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\System\SalesChannel\Context\LanguageInfo;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\Routing\RouterInterface;

/**
 * What the storefront's script is told: where to get a session, which form to show, the SDK, the
 * Pay.com method the shopper picked and Pay.com's options on the page, the shopper's saved cards
 * (brand, last four, expiry: never the pm_), what a method's own inputs can start from (the
 * shopper's email, billing name, phone and country), and the words it shows.
 */
class CheckoutConfig
{
    public function __construct(
        private readonly Settings $settings,
        private readonly Deployment $deployment,
        private readonly SavedCards $savedCards,
        private readonly SessionService $sessions,
        private readonly RouterInterface $router,
    ) {
    }

    public function sdkUrl(?string $salesChannelId): string
    {
        return $this->deployment->sdkUrl($this->settings->environment($salesChannelId));
    }

    /**
     * The confirm page: the payment form of the Pay.com method picked (`method`: "card", a method's
     * type, "other"), or with another method picked (null) only Pay.com's options, which the script
     * keeps in the list while the cart's session offers them.
     *
     * @param array<string, string> $options Pay.com's payment methods on the page: id => type
     * @return array<string, mixed>
     */
    public function forCheckout(SalesChannelContext $context, ?string $method = PaymentMethods::CARD, array $options = []): array
    {
        return [
            'mode' => $method === null ? 'options' : 'checkout',
            'sessionUrl' => $this->router->generate('frontend.pay-com.checkout.session'),
            'confirmUrl' => $this->router->generate('frontend.checkout.confirm.page'),
            'formSelector' => '#confirmOrderForm',
            'submitSelector' => '#confirmFormSubmit',
            'method' => $method ?? '',
            'methodOptions' => $options,
            // Saved cards are the card's.
            'savedCards' => $method === PaymentMethods::CARD ? $this->cards($context) : [],
            'prefill' => $method === null ? [] : self::prefill($context->getCustomer()?->getEmail(), $context->getCustomer()?->getActiveBillingAddress()),
        ] + $this->common($context);
    }

    /**
     * The pay page of an existing order, with the session it pays on.
     *
     * @param array<string, mixed> $session
     * @param string $method the type the order's payment method pays ("card", a method's, "other")
     * @return array<string, mixed>
     */
    public function forOrder(SalesChannelContext $context, OrderEntity $order, array $session, string $method = PaymentMethods::CARD): array
    {
        return [
            'mode' => 'order',
            'method' => $method,
            'session' => array_intersect_key($session, array_flip(['sessionId', 'clientSecret', 'saveCard', 'total', 'currency'])),
            'order' => ['orderId' => $order->getId(), 'returnUrl' => (string) $session['returnUrl']],
            'retryUrl' => $this->router->generate('frontend.account.edit-order.page', ['orderId' => $order->getId()]),
            'sdkUrl' => $this->sdkUrl($order->getSalesChannelId()),
            'prefill' => self::prefill($order->getOrderCustomer()?->getEmail(), $order->getBillingAddress()),
        ] + $this->common($context);
    }

    /**
     * What the shop knows for a method's own inputs (commerce-checkout's prefill), by the ids Pay.com
     * gives such inputs: the shopper's email and the billing address's names, phone and country
     * code. The script fills an input with one only while the input is empty, on the shopper's own
     * page; the values go to Pay.com's SDK with the payment, never back to the shop.
     *
     * @return array<string, string>
     */
    public static function prefill(?string $email, CustomerAddressEntity|OrderAddressEntity|null $address): array
    {
        $known = [
            'email' => $email,
            'phone' => $address?->getPhoneNumber(),
            'first_name' => $address?->getFirstName(),
            'last_name' => $address?->getLastName(),
            'country' => $address?->getCountry()?->getIso(),
        ];

        return array_map('trim', array_filter($known, static fn (?string $value): bool => $value !== null && trim($value) !== ''));
    }

    /**
     * The express buttons in a place (product, cart, offCanvas, checkout). Nothing of the shopper's:
     * product pages are cached for everyone.
     *
     * @return array<string, mixed>
     */
    public function forExpress(SalesChannelContext $context, string $place, ?string $productId = null): array
    {
        return array_filter([
            'place' => $place,
            'startUrl' => $this->router->generate('frontend.pay-com.express.start'),
            'quoteUrl' => $this->router->generate('frontend.pay-com.express.quote'),
            'orderUrl' => $this->router->generate('frontend.pay-com.express.order'),
            'productId' => $productId,
            'sdkUrl' => $this->sdkUrl($context->getSalesChannelId()),
        ], static fn (?string $value): bool => $value !== null) + self::localeOption($context->getLanguageInfo());
    }

    /**
     * The SDK's locale option, left out when the context has no language: the SDK then picks one.
     * Nullable because Shopware 6.6 allows such a context; 6.7 doesn't.
     *
     * @return array{locale?: string}
     */
    public static function localeOption(?LanguageInfo $language): array
    {
        return $language === null ? [] : ['locale' => str_replace('_', '-', $language->localeCode)];
    }

    /**
     * @return array<string, mixed>
     */
    private function common(SalesChannelContext $context): array
    {
        $salesChannelId = $context->getSalesChannelId();

        return [
            'sdkUrl' => $this->sdkUrl($salesChannelId),
            'form' => $this->settings->paymentForm($salesChannelId),
            'layout' => $this->settings->separateMethods($salesChannelId) ? Settings::LAYOUT_SEPARATE : Settings::LAYOUT_LIST,
            'walletsInList' => $this->settings->walletsInList($salesChannelId),
        ] + self::localeOption($context->getLanguageInfo());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function cards(SalesChannelContext $context): array
    {
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest() || !$this->settings->savedCards($context->getSalesChannelId())) {
            return [];
        }
        $environment = $this->sessions->environmentKey($this->settings->environment($context->getSalesChannelId()));

        return array_map(
            static fn ($card): array => $card->toPublic(),
            $this->savedCards->forCustomer($customer->getId(), $environment, $context->getContext())
        );
    }
}
