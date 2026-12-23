<?php

declare(strict_types=1);

namespace PayCom\Shopware\Express;

use PayCom\Shopware\Vendor\Commerce\Support\Money;
use PayCom\Shopware\Checkout\Attacher;
use PayCom\Shopware\Checkout\AttachRefused;
use PayCom\Shopware\Checkout\CartSessionStore;
use PayCom\Shopware\Checkout\SessionService;
use PayCom\Shopware\Checkout\SubscriptionCart;
use PayCom\Shopware\Order\OrderReader;
use PayCom\Shopware\Support\Logger;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItemFactoryRegistry;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartOrderRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Express checkout: Apple Pay and Google Pay buttons on product pages, the cart page, in the
 * off-canvas cart and at the top of the checkout (and the cart's, through the Store API). Order
 * first, as at the confirm page.
 *
 * 1. start: the session the buttons pay on, before any tap (a wallet sheet must open within the
 *    tap), with the totals to open the sheet with and what it asks for. The cart's buttons use the
 *    cart; a product page buys what its buy form has picked, from a cart of its own that is never
 *    stored, so buying one product leaves the shopper's cart as it is.
 * 2. quote: while the sheet is open, Shopware prices that cart at the address the wallet gives
 *    (ExpressPricer), in memory.
 * 3. placeOrder: once the buyer approves, the SDK's beforePay sends the payer. The order gets a
 *    customer (a guest account, or the signed-in customer: ExpressBuyer), the wallet's addresses, the
 *    shipping method picked and Pay.com as its payment, and Shopware's own order route creates it
 *    (its validation, stock, other plugins' checks). Only then is the session tied to the order's
 *    exact total (Attacher), and only then may the SDK pay, and only if the session charges what the
 *    buyer approved. The return URL decides it is paid.
 *
 * A payment that fails after the order exists keeps the order, as at the checkout: the shopper pays
 * it from Shopware's "complete payment" page.
 */
class ExpressCheckout
{
    public function __construct(
        private readonly ExpressAvailability $availability,
        private readonly ExpressPricer $pricer,
        private readonly ExpressBuyer $buyer,
        private readonly CartService $cartService,
        private readonly LineItemFactoryRegistry $lineItems,
        private readonly AbstractCartOrderRoute $cartOrderRoute,
        private readonly SessionService $sessions,
        private readonly Attacher $attacher,
        private readonly OrderReader $orders,
        private readonly Logger $logger,
    ) {
    }

    /**
     * The session and the sheet's first totals.
     *
     * @param array<string, mixed>|null $product the product page's buy form: id, quantity
     * @return array{sessionId: string, clientSecret: string, quote: array<string, mixed>, request: array{shipping: bool, email: bool, phone: bool}}
     *
     * @throws ExpressRefused
     */
    public function start(SalesChannelContext $context, string $place, ?array $product, bool $headless = false): array
    {
        $this->assertAvailable($place, $context);
        $priced = $this->pricer->price($this->cart($context, $place, $product), $context, null, '');
        $currency = $context->getCurrency()->getIsoCode();
        $amount = Money::roundToMinorUnits($priced['quote']['total']['amount'], $currency);
        if ($amount <= 0) {
            throw new ExpressRefused('payCom.express.empty', 'There is nothing to pay.');
        }
        $session = $this->sessions->forCart($context, $amount, $currency, self::slot($place), $headless);

        return [
            'sessionId' => (string) $session['sessionId'],
            'clientSecret' => (string) $session['clientSecret'],
            'quote' => $priced['quote'],
            'request' => [
                'shipping' => $priced['ships'],
                'email' => $context->getCustomer() === null,
                'phone' => $this->availability->asksPhone($context->getSalesChannelId()),
            ],
        ];
    }

    /**
     * Totals and shipping options at an address the sheet gives, with a method the buyer picked.
     *
     * @param array<string, mixed>|null $product
     * @param array<string, mixed>|null $address partial: country, state, postal code, city
     * @return array<string, mixed>
     *
     * @throws ExpressRefused
     */
    public function quote(SalesChannelContext $context, string $place, ?array $product, ?array $address, string $shippingMethodId): array
    {
        $this->assertAvailable($place, $context);
        $location = null;
        if ($address !== null && $address !== []) {
            $location = $this->buyer->location($address, $context);
            if ($location === null) {
                throw new ExpressRefused('payCom.express.noShipping', 'We do not ship to this address.');
            }
        }

        return $this->pricer->price($this->cart($context, $place, $product), $context, $location, $shippingMethodId)['quote'];
    }

    /**
     * Place the order from the approved sheet, then tie the session the buttons showed to it.
     *
     * @param array<string, mixed>|null $product
     * @param array<string, mixed> $payer from the SDK
     * @return array<string, mixed> ready (pay, then go to returnUrl), paid (the order holds a payment
     *                              already), or retry (pay the order on its pay page); contextToken
     *                              when a guest was signed in
     *
     * @throws ExpressRestart when the buttons must start again on a new session
     * @throws ExpressRefused with a message for the sheet
     */
    public function placeOrder(SalesChannelContext $context, string $place, ?array $product, string $sessionId, array $payer, string $shippingMethodId): array
    {
        $this->assertAvailable($place, $context);
        $slot = self::slot($place);
        $stored = $this->sessions->stored($context->getToken(), $slot);
        if ($stored === null || $sessionId === '' || !hash_equals((string) $stored['session_id'], $sessionId)) {
            throw new ExpressRestart('payCom.express.restart', 'Your session expired. Please try again.');
        }

        $cart = $this->cart($context, $place, $product);
        $option = \is_array($payer['shippingOption'] ?? null) ? $payer['shippingOption'] : [];
        $picked = $shippingMethodId !== '' ? $shippingMethodId : self::text($option['id'] ?? null);
        $shippingAddress = \is_array($payer['shippingAddress'] ?? null) ? $payer['shippingAddress'] : [];
        $location = $shippingAddress !== [] ? $this->buyer->location($shippingAddress, $context) : null;
        $priced = $this->pricer->price($cart, $context, $location, $picked);
        if ($priced['ships'] && ($priced['shippingMethodId'] === null || ($picked !== '' && $priced['shippingMethodId'] !== $picked))) {
            throw new ExpressRefused('payCom.express.noShipping', 'Please choose another shipping method.');
        }
        $addresses = $this->buyer->addresses($payer, $priced['ships'], $this->availability->asksPhone($context->getSalesChannelId()), $context);
        $customer = $this->buyer->customer($context, $addresses);
        $shopper = $customer['context'];
        if ($place !== ExpressAvailability::PRODUCT) {
            // Signing a guest in moved the cart to the new token.
            $cart = $this->cartService->getCart($shopper->getToken(), $shopper);
        } else {
            $cart = $this->productCart($shopper, $product);
        }

        $orderContext = $this->pricer->context(
            $shopper,
            null,
            $priced['shippingMethodId'],
            // A product page's cart is its own: Shopware deletes the cart of this token once it is ordered.
            $place === ExpressAvailability::PRODUCT ? $cart->getToken() : $shopper->getToken(),
            [
                SalesChannelContextService::BILLING_ADDRESS_ID => $customer['billingAddressId'],
                SalesChannelContextService::SHIPPING_ADDRESS_ID => $customer['shippingAddressId'],
            ]
        );

        try {
            $placed = $this->cartOrderRoute->order($cart, $orderContext, new RequestDataBag())->getOrder();
        } catch (CartException $e) {
            $this->logger->info('Express checkout: Shopware refused the order', ['error' => $e->getErrorCode()]);

            throw new ExpressRefused('payCom.express.orderFailed', 'Your order could not be placed. Please try again.');
        }
        $order = $this->orders->find($placed->getId(), $shopper->getContext()) ?? $placed;

        try {
            $answer = $this->attacher->attach($order, $sessionId, $shopper, $slot);
        } catch (AttachRefused $e) {
            throw new ExpressRefused($e->snippet, $e->getMessage());
        }
        $this->logger->info('Express order placed', ['order_id' => $order->getId(), 'place' => $place]);
        if (!empty($answer['remount'])) {
            // The session couldn't take the order (it expired, say): the order has a new one, paid on its pay page.
            $answer = ['retry' => true, 'orderId' => $order->getId()];
        }

        return array_intersect_key($answer, array_flip(['ready', 'paid', 'retry', 'orderId', 'returnUrl']))
            + ($customer['rotated'] ? ['contextToken' => $shopper->getToken()] : []);
    }

    /**
     * Where a place's session is kept: a product page's own cart, the cart's express buttons, or, at
     * the top of the checkout, the checkout's own session, which the confirm page's payment form
     * shows too (one session, one Pay.com checkout on the page).
     */
    public static function slot(string $place): string
    {
        return match ($place) {
            ExpressAvailability::PRODUCT => CartSessionStore::SLOT_EXPRESS,
            ExpressAvailability::CHECKOUT => CartSessionStore::SLOT_CHECKOUT,
            default => CartSessionStore::SLOT_EXPRESS_CART,
        };
    }

    /**
     * @param array<string, mixed>|null $product
     *
     * @throws ExpressRefused
     */
    private function cart(SalesChannelContext $context, string $place, ?array $product): Cart
    {
        if ($place === ExpressAvailability::PRODUCT) {
            return $this->productCart($context, $product);
        }
        $cart = $this->cartService->getCart($context->getToken(), $context);
        ExpressPricer::assertBuyable($cart);
        if (SubscriptionCart::in($cart, $context)) {
            // Its renewals charge the card this order saves, which a wallet's button doesn't.
            throw new ExpressRefused('payCom.express.unavailable', 'A subscription can\'t be bought with express checkout.');
        }

        return $cart;
    }

    /**
     * What the product page's buy form picked, in a cart of its own.
     *
     * @param array<string, mixed>|null $product
     *
     * @throws ExpressRefused
     */
    private function productCart(SalesChannelContext $context, ?array $product): Cart
    {
        $id = self::text($product['id'] ?? null);
        $quantity = is_numeric($product['quantity'] ?? null) ? (int) $product['quantity'] : 1;
        if (!Uuid::isValid($id) || $quantity < 1 || $quantity > 10000) {
            throw new ExpressRefused('payCom.express.chooseOptions', 'Please choose the product first.');
        }
        $cart = new Cart(Random::getAlphanumericString(32));

        try {
            $cart->add($this->lineItems->create([
                'id' => $id,
                'type' => LineItem::PRODUCT_LINE_ITEM_TYPE,
                'referencedId' => $id,
                'quantity' => $quantity,
            ], $context));
        } catch (\Throwable) {
            throw new ExpressRefused('payCom.express.chooseOptions', 'This product can\'t be bought right now.');
        }

        return $cart;
    }

    /** @throws ExpressRefused */
    private function assertAvailable(string $place, SalesChannelContext $context): void
    {
        if (!$this->availability->enabled($place, $context)) {
            throw new ExpressRefused('payCom.express.unavailable', 'Express checkout is not available here.');
        }
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? trim($value) : '';
    }
}
