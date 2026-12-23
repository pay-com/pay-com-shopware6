<?php

declare(strict_types=1);

namespace PayCom\Shopware\Order;

use PayCom\Shopware\Vendor\Commerce\Api\Client;
use PayCom\Shopware\Vendor\Commerce\Finalizer\FinalizeResult;
use PayCom\Shopware\Vendor\Commerce\Finalizer\Outcome;
use PayCom\Shopware\Vendor\Commerce\Recurring\RenewalCharger;
use PayCom\Shopware\Vendor\Commerce\Support\Lock;
use PayCom\Shopware\Checkout\OrderFields;
use PayCom\Shopware\Config\Deployment;
use PayCom\Shopware\Entity\OrderLink\OrderLinkEntity;
use PayCom\Shopware\Support\Logger;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;

/**
 * A subscription's renewal orders (Shopware's commercial Subscriptions): each is charged server to
 * server with the card the subscription's first order saved (commerce-core's RenewalCharger), then the
 * Finalizer reads the charge back, as for any payment.
 *
 * Each try has its own number, and so its own idempotency key, kept on the order's link with the
 * amount and the time before it is sent. A try whose answer was lost stays open: the next call, the
 * reconciler (recover()) or the charge's own webhook (adopt()) finds what became of it, and no other
 * try starts before. A try that was declined is over: the next one is a new charge.
 */
class Renewals
{
    private const LOCK_WAIT_SECONDS = 10;

    public function __construct(
        private readonly Settlement $settlement,
        private readonly LinkRepository $links,
        private readonly OrderReader $orders,
        private readonly OrderFields $fields,
        private readonly SessionBlocker $blocker,
        private readonly Lock $lock,
        private readonly Logger $logger,
        private readonly Deployment $deployment,
    ) {
    }

    /**
     * @param OrderLinkEntity $saved the link of the subscription's order whose card is charged
     *
     * @throws PaymentActionFailed when the renewal can't be charged now
     */
    public function charge(OrderEntity $order, OrderLinkEntity $saved, string $transactionId, string $subscriptionId, Context $context): FinalizeResult
    {
        return $this->locked($order->getId(), function () use ($order, $saved, $transactionId, $subscriptionId, $context): FinalizeResult {
            $orderId = $order->getId();
            $link = $this->links->forOrder($orderId, $context);
            if ($link !== null) {
                $earlier = $this->earlierPayment($link, $order, $context);
                if ($earlier !== null) {
                    return $earlier;
                }
            }
            if (OrderReader::amount($order) === 0) {
                $this->settlement->settleFree($order, $context);

                return new FinalizeResult(Outcome::PAID, 'The renewal costs nothing.');
            }

            // Kept before the charge is sent: whatever happens to its answer, it can be found again.
            $this->links->save($orderId, [
                'orderTransactionId' => $transactionId,
                'salesChannelId' => $order->getSalesChannelId(),
                'sessionId' => null,
                'reference' => $this->fields->reference($order, $link),
                'environment' => $saved->getEnvironment(),
                'customerReference' => $saved->getCustomerReference(),
                'subscriptionId' => $subscriptionId,
                'savedPaymentMethod' => $saved->getSavedPaymentMethod(),
                'paymentState' => PaymentState::PENDING,
                'renewalAttempt' => (int) $link?->getRenewalAttempt() + 1,
                'chargedAmount' => OrderReader::amount($order),
                'paymentStartedAt' => new \DateTimeImmutable(),
            ] + OrderLinkEntity::NO_PAYMENT, $context);
            [$link, $client] = $this->linkAndClient($orderId, $context);

            return $this->charger($client, $context)->charge(
                OrderGateway::snapshot($order, $link),
                (string) $link->getSavedPaymentMethod(),
                (string) $link->getCustomerReference(),
                (int) $link->getRenewalAttempt(),
                self::description($order),
                self::metadata($link)
            );
        });
    }

    /** Whether the order's last renewal try has no answer yet. */
    public static function isUnanswered(OrderLinkEntity $link): bool
    {
        return (int) $link->getRenewalAttempt() > 0
            && (string) $link->getSessionId() === ''
            && (string) $link->getRenewalChargeId() === '';
    }

    /** Ask again for the charge of a try whose answer was lost, with the same key and amount. */
    public function recover(string $orderId, Context $context): FinalizeResult
    {
        return $this->locked($orderId, function () use ($orderId, $context): FinalizeResult {
            $order = $this->orders->find($orderId, $context);
            [$link] = $this->linkAndClient($orderId, $context);
            if ($order === null || $link->getPaymentState() !== PaymentState::PENDING || !self::isUnanswered($link)) {
                return $this->settlement->settle($orderId, 'reconciler', $context);
            }

            return $this->ask($link, $order, $context);
        });
    }

    /**
     * A webhook brought a charge the order doesn't know: a renewal's whose answer was lost, whichever
     * try it was. One that comes after the order was paid is given back.
     *
     * @return FinalizeResult|null null when it isn't this order's
     */
    public function adopt(OrderLinkEntity $link, string $chargeId, Context $context): ?FinalizeResult
    {
        $orderId = $link->getOrderId();

        return $this->locked($orderId, function () use ($orderId, $chargeId, $context): ?FinalizeResult {
            $order = $this->orders->find($orderId, $context);
            [$link, $client] = $this->linkAndClient($orderId, $context);
            if ($order === null) {
                return null;
            }
            $result = $this->charger($client, $context)->adopt(OrderGateway::snapshot($order, $link), $chargeId, ['subscription_id' => (string) $link->getSubscriptionId()]);
            if ($result === null) {
                $this->logger->warning('Pay.com charge is not one of the order\'s renewal charges', ['order_id' => $orderId, 'charge_id' => $chargeId]);
            }

            return $result;
        });
    }

    /**
     * What became of the payment the renewal order already has, or null when it can be charged.
     *
     * @throws PaymentActionFailed
     */
    private function earlierPayment(OrderLinkEntity $link, OrderEntity $order, Context $context): ?FinalizeResult
    {
        if (\in_array($link->getPaymentState(), PaymentState::HOLDING, true)) {
            return new FinalizeResult(Outcome::ALREADY_FINAL, 'The renewal order has a payment already.', $link->getPaymentId());
        }
        if ($link->getPaymentState() === PaymentState::PENDING && self::isUnanswered($link)) {
            return $this->ask($link, $order, $context);
        }
        if ($link->getPaymentState() === PaymentState::PENDING && (string) $link->getRenewalChargeId() !== '') {
            return $this->settlement->settle($order->getId(), 'renewal', $context);
        }
        if ((string) $link->getSessionId() === '') {
            return null;
        }
        // The customer started to pay it by hand.
        switch ($this->blocker->block($link, $context)) {
            case SessionBlocker::IN_FLIGHT:
                return new FinalizeResult(Outcome::PENDING, 'The customer\'s own payment for this renewal is being processed.');
            case SessionBlocker::UNKNOWN:
                throw new PaymentActionFailed(PaymentActionFailed::NO_ANSWER);
            case SessionBlocker::PROCESSED:
                $result = $this->settlement->settle($order->getId(), 'renewal', $context);

                return Settlement::holdsPayment($result) ? $result : null;
        }

        return null;
    }

    private function ask(OrderLinkEntity $link, OrderEntity $order, Context $context): FinalizeResult
    {
        [, $client] = $this->linkAndClient($order->getId(), $context);
        $snapshot = OrderGateway::snapshot($order, $link);
        // The same request as before, whatever the merchant changed on the order since.
        $snapshot->amount = $link->getChargedAmount() ?? $snapshot->amount;
        $started = $link->getPaymentStartedAt() ?? $link->getCreatedAt();

        return $this->charger($client, $context)->recover(
            $snapshot,
            (string) $link->getSavedPaymentMethod(),
            (string) $link->getCustomerReference(),
            (int) $link->getRenewalAttempt(),
            self::description($order),
            self::metadata($link),
            $started !== null ? max(0, time() - $started->getTimestamp()) : \PHP_INT_MAX
        );
    }

    private function charger(Client $client, Context $context): RenewalCharger
    {
        return new RenewalCharger(
            $client,
            $this->settlement->finalizer($client, $context),
            $this->settlement->gateway($context),
            $this->logger,
            substr(hash('sha256', $this->deployment->siteKey()), 0, 12)
        );
    }

    private static function description(OrderEntity $order): string
    {
        return \sprintf('Subscription renewal, order %s', (string) $order->getOrderNumber());
    }

    /**
     * @return array<string, string>
     */
    private static function metadata(OrderLinkEntity $link): array
    {
        return ['subscription_id' => (string) $link->getSubscriptionId(), 'attempt' => (string) $link->getRenewalAttempt()];
    }

    /**
     * @return array{OrderLinkEntity, Client}
     */
    private function linkAndClient(string $orderId, Context $context): array
    {
        $link = $this->links->forOrder($orderId, $context);
        $client = $link !== null ? $this->settlement->clientFor($link) : null;
        if ($link === null || $client === null) {
            throw new PaymentActionFailed('The key the subscription was paid with is gone.');
        }

        return [$link, $client];
    }

    /**
     * @template T
     *
     * @param \Closure(): T $do
     *
     * @return T
     */
    private function locked(string $orderId, \Closure $do): mixed
    {
        return $this->lock->synchronized('pay-com-money-' . $orderId, self::LOCK_WAIT_SECONDS, $do);
    }
}
