<?php

declare(strict_types=1);

namespace PayCom\Shopware\Checkout;

use PayCom\Shopware\Vendor\Commerce\Api\ApiException;
use PayCom\Shopware\Vendor\Commerce\Api\Client;
use PayCom\Shopware\Vendor\Commerce\Checkout\SessionLifetime;
use PayCom\Shopware\Vendor\Commerce\Support\Money;
use PayCom\Shopware\Api\ClientFactory;
use PayCom\Shopware\Config\Deployment;
use PayCom\Shopware\Config\Settings;
use PayCom\Shopware\Entity\OrderLink\OrderLinkEntity;
use PayCom\Shopware\Order\LinkRepository;
use PayCom\Shopware\Order\OrderReader;
use PayCom\Shopware\Order\PaymentState;
use PayCom\Shopware\Support\RateLimit;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Pay.com payment sessions for a shopper's cart and for orders.
 *
 * One session per cart is kept (CartSessionStore) and reused while the sales channel, shopper,
 * currency, environment and save mode stay the same and the session is less than a day old
 * (SessionLifetime); a new total is PATCHed. setup_future_usage can only be set when a session is
 * made, so a session is reused only for the same save mode. It makes Pay.com save every card, so only
 * a card that must be saved (a subscription's) asks for it: with optional saving, the shopper's tick
 * in the payment form is enough.
 */
class SessionService
{
    public function __construct(
        private readonly ClientFactory $clients,
        private readonly CartSessionStore $store,
        private readonly CustomerReference $references,
        private readonly Settings $settings,
        private readonly OrderFields $fields,
        private readonly LinkRepository $links,
        private readonly ReturnUrls $returnUrls,
        private readonly RateLimit $limit,
        private readonly Deployment $deployment,
    ) {
    }

    /**
     * The session for the shopper's cart (or a product page's own cart), made or reused.
     *
     * @param bool $mustSave the cart starts a subscription, whose renewals charge this card
     *
     * @return array<string, mixed> what the page is told (see shown())
     */
    public function forCart(SalesChannelContext $context, int $amount, string $currency, string $slot = CartSessionStore::SLOT_CHECKOUT, bool $headless = false, bool $mustSave = false): array
    {
        $salesChannelId = $context->getSalesChannelId();
        $environment = $this->settings->environment($salesChannelId);
        $customer = $context->getCustomer();
        $stored = $this->store->get($context->getToken(), $slot);
        $reference = $customer !== null
            ? $this->references->forCustomer($customer, $context->getContext())
            : (\is_string($stored['customer_reference'] ?? null) && str_starts_with($stored['customer_reference'], 'sw-guest-')
                ? $stored['customer_reference']
                : 'sw-guest-' . Uuid::randomHex());
        $saveMode = match (true) {
            $mustSave => Settings::SAVE_REQUIRED,
            $slot === CartSessionStore::SLOT_CHECKOUT => $this->settings->saveMode($salesChannelId, $customer !== null && !$customer->getGuest()),
            default => Settings::SAVE_OFF,
        };
        $currency = strtolower($currency);

        $same = $stored !== null
            && ($stored['order_id'] ?? null) === null
            && ($stored['sales_channel_id'] ?? null) === $salesChannelId
            && ($stored['environment'] ?? null) === $this->environmentKey($environment)
            && ($stored['customer_reference'] ?? null) === $reference
            && ($stored['currency'] ?? null) === $currency
            && ($stored['save_mode'] ?? null) === $saveMode
            && ($stored['headless'] ?? false) === $headless
            && self::isFresh($stored);
        if ($same) {
            if ((int) $stored['amount'] === $amount) {
                return self::shown($stored);
            }

            try {
                $this->client($stored)->updatePaymentSession((string) $stored['session_id'], ['amount' => $amount, 'currency' => $currency]);
                $stored['amount'] = $amount;
                $this->store->put($context->getToken(), $slot, $stored);

                return self::shown($stored);
            } catch (ApiException) {
                // Processed or expired: a new one.
                $this->store->forget($context->getToken(), $slot);
            }
        }

        $created = $this->create($salesChannelId, $environment, $amount, $currency, $reference, $saveMode, [], $headless, $customer?->getId() ?? $context->getToken());
        $this->store->put($context->getToken(), $slot, $created);

        return self::shown($created);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function stored(string $contextToken, string $slot): ?array
    {
        $stored = $this->store->get($contextToken, $slot);
        if ($stored === null || empty($stored['session_id']) || empty($stored['client_secret']) || empty($stored['return_token'])) {
            return null;
        }

        return $stored;
    }

    public function forget(string $contextToken, string $slot): void
    {
        $this->store->forget($contextToken, $slot);
    }

    /**
     * PATCH the shown session to the order: exact total, reference, metadata.order_id, billing and
     * shipping. The order owns the session then; the cart's slot lets go of it.
     *
     * @param array<string, mixed> $stored
     *
     * @throws ApiException when Pay.com refuses (a payment in flight, the session processed or expired)
     */
    public function tieToOrder(OrderEntity $order, array $stored, string $contextToken, string $slot, ?string $subscriptionId, Context $context): void
    {
        $fields = $this->fields->forOrder($order, $this->links->forOrder($order->getId(), $context));
        $this->client($stored)->updatePaymentSession((string) $stored['session_id'], $fields);
        $this->link($order, $stored, (string) $fields['reference'], $subscriptionId, $context);
        $this->store->forget($contextToken, $slot);
        $this->store->put($contextToken, CartSessionStore::SLOT_ORDER, [
            'order_id' => $order->getId(),
            'amount' => (int) $fields['amount'],
            'currency' => (string) $fields['currency'],
        ] + $stored);
    }

    /**
     * A new session made for the order itself (the shown one couldn't take it, or the order is paid
     * again from Shopware's "complete payment" page).
     *
     * @return array<string, mixed> what the page is told, with the order's return URL
     */
    public function createForOrder(OrderEntity $order, ?string $contextToken, string $saveMode, ?string $subscriptionId, Context $context, bool $headless = false): array
    {
        $link = $this->links->forOrder($order->getId(), $context);
        $fields = $this->fields->forOrder($order, $link);
        $salesChannelId = $order->getSalesChannelId();
        $customerId = $order->getOrderCustomer()?->getCustomerId();
        $reference = $link?->getCustomerReference()
            ?? ($customerId !== null ? $this->references->existing($customerId, $context) : null)
            ?? 'sw-guest-' . Uuid::randomHex();
        $extra = $fields;
        unset($extra['amount'], $extra['currency']);
        $created = $this->create($salesChannelId, $this->settings->environment($salesChannelId), (int) $fields['amount'], (string) $fields['currency'], $reference, $saveMode, $extra, $headless, $customerId ?? $contextToken ?? '');
        $created['order_id'] = $order->getId();
        $this->link($order, $created, (string) $fields['reference'], $subscriptionId, $context);
        if ($contextToken !== null) {
            $this->store->put($contextToken, CartSessionStore::SLOT_ORDER, $created);
        }

        return self::shown($created) + ['returnUrl' => $this->returnUrls->build((string) $created['return_token'], $salesChannelId, $headless)];
    }

    /**
     * The session kept for paying this order on the pay page, if it still is this order's, charges
     * its total and is young enough to be paid.
     *
     * @return array<string, mixed>|null
     */
    public function storedForOrder(string $contextToken, OrderEntity $order): ?array
    {
        $stored = $this->stored($contextToken, CartSessionStore::SLOT_ORDER);
        $link = $this->links->forOrder($order->getId());
        if ($stored === null || ($stored['order_id'] ?? null) !== $order->getId() || $link === null || $link->getSessionId() !== $stored['session_id']
            || (int) $stored['amount'] !== OrderReader::amount($order) || $stored['currency'] !== OrderReader::currency($order)
            || !self::isFresh($stored)
        ) {
            return null;
        }

        return $stored;
    }

    /**
     * Whether a kept session can still be paid (Pay.com ends it after a day).
     *
     * @param array<string, mixed> $stored
     */
    public static function isFresh(array $stored): bool
    {
        return SessionLifetime::isFresh(isset($stored['created_at']) ? (int) $stored['created_at'] : null);
    }

    /**
     * Makes sure nothing can be paid on a kept session any more.
     *
     * @param array<string, mixed> $stored
     *
     * @return string one of SessionRelease::*
     */
    public function release(array $stored): string
    {
        return $this->client($stored)->releasePaymentSession((string) $stored['session_id']);
    }

    /**
     * @param array<string, mixed> $stored
     */
    public function returnUrl(array $stored): string
    {
        return $this->returnUrls->build((string) $stored['return_token'], (string) $stored['sales_channel_id'], (bool) ($stored['headless'] ?? false));
    }

    /**
     * What the page gets: never the return token.
     *
     * @param array<string, mixed> $session
     * @return array<string, mixed>
     */
    public static function shown(array $session): array
    {
        $currency = (string) $session['currency'];

        return [
            'sessionId' => (string) $session['session_id'],
            'clientSecret' => (string) $session['client_secret'],
            'total' => Money::fromMinorUnits((int) $session['amount'], $currency),
            'amount' => (int) $session['amount'],
            'currency' => strtoupper($currency),
            'saveCard' => (string) $session['save_mode'],
            'environment' => (string) explode(':', (string) $session['environment'])[1],
        ];
    }

    /**
     * @param array<string, mixed> $stored
     */
    public function client(array $stored): Client
    {
        $environment = (string) (explode(':', (string) ($stored['environment'] ?? ''))[1] ?? '');

        return $this->clients->forEnvironment($environment, (string) $stored['sales_channel_id']);
    }

    public function environmentKey(string $environment): string
    {
        return $this->deployment->stack()->name() . ':' . $environment;
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function create(string $salesChannelId, string $environment, int $amount, string $currency, string $reference, string $saveMode, array $extra, bool $headless, string $shopper): array
    {
        $client = $this->clients->forEnvironment($environment, $salesChannelId);
        $this->limit->hit($shopper);
        $token = ReturnUrls::newToken();
        $params = array_merge([
            'amount' => $amount,
            'currency' => $currency,
            'customer_reference_id' => $reference,
            'capture' => $this->settings->captureAutomatically($salesChannelId),
            'return_url' => $this->returnUrls->build($token, $salesChannelId, $headless),
            'metadata' => ['source' => 'shopware'],
        ], $extra);
        if ($saveMode === Settings::SAVE_REQUIRED) {
            $params['setup_future_usage'] = 'off_session';
        }
        $session = $client->createPaymentSession($params, 'pay-com-' . Uuid::randomHex());
        if ($session->clientSecret === null || $session->clientSecret === '') {
            throw new \RuntimeException('Pay.com did not return a client secret.');
        }

        return [
            'sales_channel_id' => $salesChannelId,
            'environment' => $this->environmentKey($environment),
            'session_id' => $session->id,
            'client_secret' => $session->clientSecret,
            'return_token' => $token,
            'amount' => $amount,
            'currency' => $currency,
            'customer_reference' => $reference,
            'save_mode' => $saveMode,
            'headless' => $headless,
            'order_id' => null,
            'created_at' => time(),
        ];
    }

    /**
     * @param array<string, mixed> $session
     */
    private function link(OrderEntity $order, array $session, string $reference, ?string $subscriptionId, Context $context): void
    {
        $fields = [
            'orderTransactionId' => OrderReader::payComTransaction($order)?->getId(),
            'salesChannelId' => $order->getSalesChannelId(),
            'sessionId' => (string) $session['session_id'],
            'reference' => $reference,
            'environment' => (string) $session['environment'],
            'returnTokenHash' => LinkRepository::hashToken((string) $session['return_token']),
            'customerReference' => (string) $session['customer_reference'],
            'saveMode' => (string) $session['save_mode'],
            'paymentState' => PaymentState::PENDING,
        ];
        if ($subscriptionId !== null) {
            $fields['subscriptionId'] = $subscriptionId;
        }
        if ($this->links->forOrder($order->getId(), $context)?->getSessionId() !== $fields['sessionId']) {
            // Another payment: nothing the order knew about the earlier one holds for it.
            $fields += OrderLinkEntity::NO_PAYMENT + ['paymentStartedAt' => (new \DateTimeImmutable())->setTimestamp((int) ($session['created_at'] ?? time()))];
        }
        $this->links->save($order->getId(), $fields, $context);
    }
}
