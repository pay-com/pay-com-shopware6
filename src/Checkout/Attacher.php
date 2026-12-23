<?php

declare(strict_types=1);

namespace PayCom\Shopware\Checkout;

use PayCom\Shopware\Vendor\Commerce\Api\ApiException;
use PayCom\Shopware\Vendor\Commerce\Checkout\SessionRelease;
use PayCom\Shopware\Config\Settings;
use PayCom\Shopware\Entity\OrderLink\OrderLinkEntity;
use PayCom\Shopware\Order\LinkRepository;
use PayCom\Shopware\Order\OrderReader;
use PayCom\Shopware\Order\PaymentState;
use PayCom\Shopware\Order\SessionBlocker;
use PayCom\Shopware\Order\Settlement;
use PayCom\Shopware\Support\Logger;
use PayCom\Shopware\Support\TooManySessions;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Ties the session the shopper's page shows to the order Shopware just created (the payment handler's
 * pay(), or the Store API's attach): the order's exact total, reference and metadata.order_id. Only
 * the shopper's own order, paid with Pay.com, can be attached. If the session can't take the order
 * (processed, too old, another shopper's), the order gets a new session the page pays instead; a
 * session never charges a stale amount. An order whose payment is being processed (a bank payment
 * waits days for its funds) keeps its session and is never charged again meanwhile.
 *
 * Answers, for the page:
 * - ['ready' => true, 'orderId', 'returnUrl', 'source'?]: pay the shown session now;
 * - ['remount' => true, 'orderId', 'returnUrl', 'sessionId', 'clientSecret', 'source'?, …]: pay this session instead;
 * - ['paid' => true, 'orderId']: the order is paid already (or costs nothing), show it.
 */
class Attacher
{
    public function __construct(
        private readonly SessionService $sessions,
        private readonly LinkRepository $links,
        private readonly Settlement $settlement,
        private readonly SessionBlocker $blocker,
        private readonly Settings $settings,
        private readonly Logger $logger,
    ) {
    }

    /**
     * @param string|null $source the pm_ of a saved card the shopper picked, already checked to be theirs
     *
     * @return array<string, mixed>
     *
     * @throws AttachRefused
     * @throws TooManySessions
     */
    public function attach(
        OrderEntity $order,
        ?string $shownSessionId,
        SalesChannelContext $context,
        string $slot = CartSessionStore::SLOT_CHECKOUT,
        ?string $source = null,
        ?string $subscriptionId = null,
        bool $headless = false,
    ): array {
        $this->assertPayable($order, $context);
        $orderId = $order->getId();
        $link = $this->links->forOrder($orderId, $context->getContext());
        if ($link !== null && \in_array($link->getPaymentState(), PaymentState::HOLDING, true)) {
            return $this->paid($order);
        }

        $stored = $this->sessions->stored($context->getToken(), $slot);
        if ($link !== null && ($stored === null || $link->getSessionId() !== $stored['session_id'])
            && $this->settleEarlierPayment($order, $link, $context)
        ) {
            return $this->paid($order);
        }
        if (OrderReader::amount($order) === 0) {
            $this->settlement->settleFree($order, $context->getContext());

            return $this->paid($order);
        }

        if ($stored === null
            || $shownSessionId === null
            || !hash_equals((string) $stored['session_id'], $shownSessionId)
            || ($stored['sales_channel_id'] ?? null) !== $order->getSalesChannelId()
            || ($stored['environment'] ?? null) !== $this->environmentKey($order)
            || !SessionService::isFresh($stored)
            || ($subscriptionId !== null && ($stored['save_mode'] ?? '') !== Settings::SAVE_REQUIRED)
        ) {
            return $this->remount($order, $context, $subscriptionId, $headless, $source);
        }

        try {
            $this->sessions->tieToOrder($order, $stored, $context->getToken(), $slot, $subscriptionId, $context->getContext());
        } catch (ApiException $e) {
            $this->logger->info('Pay.com session could not take the order', ['order_id' => $orderId, 'error' => $e->errorCode() ?? $e->httpStatus()]);
            $released = $this->sessions->release($stored);
            $link = $this->links->forOrder($orderId, $context->getContext());
            $own = $link !== null && $link->getSessionId() === $stored['session_id'];
            if ($released === SessionRelease::IN_PROGRESS) {
                if ($own) {
                    $this->links->seenInProgress($link, $context->getContext());
                }

                throw AttachRefused::inProgress();
            }
            if ($released === SessionRelease::COMPLETED && $own
                && Settlement::holdsPayment($this->settlement->settle($orderId, 'attach', $context->getContext()))
            ) {
                return $this->paid($order);
            }

            // Every payment on it would be declined now.
            $this->sessions->forget($context->getToken(), $slot);

            return $this->remount($order, $context, $subscriptionId, $headless, $source);
        }

        return array_filter([
            'ready' => true,
            'orderId' => $orderId,
            'returnUrl' => $this->sessions->returnUrl($stored),
            'source' => $source,
        ], static fn ($value): bool => $value !== null);
    }

    /**
     * The session to pay an existing order with on the pay page (Shopware's "complete payment"): the
     * one kept for it in this shopper's context while it can still be paid, or a new one after the
     * earlier is blocked.
     *
     * @return array<string, mixed>
     *
     * @throws AttachRefused
     * @throws TooManySessions
     */
    public function forPayPage(OrderEntity $order, SalesChannelContext $context, ?string $subscriptionId = null): array
    {
        $this->assertPayable($order, $context);
        $link = $this->links->forOrder($order->getId(), $context->getContext());
        if ($link !== null && \in_array($link->getPaymentState(), PaymentState::HOLDING, true)) {
            return $this->paid($order);
        }
        $stored = $this->sessions->storedForOrder($context->getToken(), $order);
        if ($stored !== null && $link !== null && $link->getPaymentState() === PaymentState::PENDING
            && ($stored['environment'] ?? null) === $this->environmentKey($order)
            && ($stored['save_mode'] ?? null) === $this->saveMode($order, $context, $subscriptionId)
        ) {
            // One with an unfinished payment is released below: a bank confirmation the shopper gave up
            // on never keeps them from paying another way.
            if ($this->settlement->sessionProgress($link, $context->getContext()) === Settlement::SESSION_OPEN) {
                return SessionService::shown($stored) + ['orderId' => $order->getId(), 'returnUrl' => $this->sessions->returnUrl($stored)];
            }
        }
        if ($link !== null && $this->settleEarlierPayment($order, $link, $context)) {
            return $this->paid($order);
        }
        if (OrderReader::amount($order) === 0) {
            $this->settlement->settleFree($order, $context->getContext());

            return $this->paid($order);
        }

        return $this->remount($order, $context, $subscriptionId, false, null) + ['ready' => true];
    }

    /** The stack and environment a new payment for this order is made in ("production:sandbox"). */
    public function environmentKey(OrderEntity $order): string
    {
        return $this->sessions->environmentKey($this->settings->environment($order->getSalesChannelId()));
    }

    /** @throws AttachRefused */
    private function assertPayable(OrderEntity $order, SalesChannelContext $context): void
    {
        if (OrderReader::payComTransaction($order) === null) {
            throw AttachRefused::notPayable();
        }
        $customerId = $context->getCustomer()?->getId();
        if ($customerId === null || $order->getOrderCustomer()?->getCustomerId() !== $customerId) {
            throw AttachRefused::notPayable();
        }
        if ($order->getSalesChannelId() !== $context->getSalesChannelId()) {
            throw AttachRefused::notPayable();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function remount(OrderEntity $order, SalesChannelContext $context, ?string $subscriptionId, bool $headless, ?string $source): array
    {
        $created = $this->sessions->createForOrder($order, $context->getToken(), $this->saveMode($order, $context, $subscriptionId), $subscriptionId, $context->getContext(), $headless);

        return [
            'remount' => true,
            'orderId' => $order->getId(),
            'message' => 'Please check your payment details and pay again.',
        ] + $created + ($source !== null ? ['source' => $source] : []);
    }

    private function saveMode(OrderEntity $order, SalesChannelContext $context, ?string $subscriptionId): string
    {
        $customer = $context->getCustomer();

        return $subscriptionId !== null
            ? Settings::SAVE_REQUIRED
            : $this->settings->saveMode($order->getSalesChannelId(), $customer !== null && !$customer->getGuest());
    }

    /**
     * The order had another payment: make sure nothing can be paid on its session any more, or
     * finalize what was. An order whose session Pay.com couldn't be asked about keeps it.
     *
     * @return bool whether the order holds a payment
     *
     * @throws AttachRefused while a payment is being processed, or Pay.com doesn't answer
     */
    private function settleEarlierPayment(OrderEntity $order, OrderLinkEntity $link, SalesChannelContext $context): bool
    {
        if ((string) $link->getSessionId() === '') {
            return $this->settleRenewal($order, $link, $context);
        }
        if ($link->getPaymentState() === PaymentState::FAILED
            || ($link->getPaymentState() === PaymentState::CANCELLED && (string) $link->getPaymentId() !== '')
        ) {
            // That session is over: nothing can complete on it. Finalizing it again would fail a
            // payment Shopware just reopened.
            return false;
        }
        switch ($this->blocker->block($link, $context->getContext())) {
            case SessionBlocker::IN_FLIGHT:
                throw AttachRefused::inProgress();
            case SessionBlocker::UNKNOWN:
                throw AttachRefused::tryAgain();
            case SessionBlocker::PROCESSED:
                return Settlement::holdsPayment($this->settlement->settle($order->getId(), 'attach', $context->getContext()));
            case SessionBlocker::BLOCKED:
                // Every payment on it would be declined now: not shown again, also when no new one can be made.
                $this->links->save($order->getId(), ['paymentState' => PaymentState::CANCELLED], $context->getContext());
        }

        return false;
    }

    /** A renewal order the customer pays by hand: never while the charge of its saved card may still go through. */
    private function settleRenewal(OrderEntity $order, OrderLinkEntity $link, SalesChannelContext $context): bool
    {
        if ($link->getPaymentState() !== PaymentState::PENDING || (int) $link->getRenewalAttempt() === 0) {
            return false;
        }
        if ((string) $link->getRenewalChargeId() !== ''
            && Settlement::holdsPayment($this->settlement->settle($order->getId(), 'attach', $context->getContext()))
        ) {
            return true;
        }
        if ($this->links->forOrder($order->getId(), $context->getContext())?->getPaymentState() === PaymentState::PENDING) {
            throw AttachRefused::inProgress();
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function paid(OrderEntity $order): array
    {
        return ['paid' => true, 'orderId' => $order->getId()];
    }
}
