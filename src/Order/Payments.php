<?php

declare(strict_types=1);

namespace PayCom\Shopware\Order;

use PayCom\Shopware\Vendor\Commerce\Api\ApiException;
use PayCom\Shopware\Vendor\Commerce\Api\Client;
use PayCom\Shopware\Vendor\Commerce\Api\PaymentActions;
use PayCom\Shopware\Vendor\Commerce\Api\TransportException;
use PayCom\Shopware\Vendor\Commerce\Api\UnknownOutcomeException;
use PayCom\Shopware\Vendor\Commerce\Finalizer\FinalizeResult;
use PayCom\Shopware\Vendor\Commerce\Support\Lock;
use PayCom\Shopware\Vendor\Commerce\Support\Money;
use PayCom\Shopware\Vendor\Commerce\Support\Redact;
use PayCom\Shopware\Entity\OrderLink\OrderLinkEntity;
use PayCom\Shopware\Support\Logger;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;

/**
 * Money moves an admin (or a shipment, or Shopware's own refund API) starts on an order: capture and
 * void an authorization, refund a charge. Each goes through commerce-core's PaymentActions with a key tied
 * to what makes it unique, so an action whose answer was lost can be repeated; it is serialized per
 * order, and followed by the Finalizer reading the result back: the order's state changes only from
 * what the API says.
 */
class Payments
{
    private const LOCK_WAIT_SECONDS = 10;

    public function __construct(
        private readonly Settlement $settlement,
        private readonly LinkRepository $links,
        private readonly OrderReader $orders,
        private readonly TransactionStates $states,
        private readonly Lock $lock,
        private readonly Logger $logger,
    ) {
    }

    /** Capture the order's authorization in full; the capture's charge is kept for refunds. */
    public function capture(string $orderId, Context $context, string $trigger = 'admin'): FinalizeResult
    {
        return $this->lock->synchronized('pay-com-money-' . $orderId, self::LOCK_WAIT_SECONDS, function () use ($orderId, $context, $trigger): FinalizeResult {
            [$link, $client] = $this->linkAndClient($orderId, $context);
            $holdId = (string) $link->getPaymentId();
            if ($link->getPaymentState() !== PaymentState::AUTHORIZED || !str_starts_with($holdId, 'hld_')) {
                throw new PaymentActionFailed('This order has no Pay.com authorization to capture.');
            }
            $order = $this->orders->find($orderId, $context);
            $amount = $order !== null ? OrderGateway::snapshot($order, $link)->amount : null;

            $charge = self::attempt(
                static fn (): array => (new PaymentActions($client))->capture($holdId, $amount, 'capture-' . $orderId . '-' . $holdId),
                'Pay.com could not capture the payment: '
            );
            $chargeId = self::chargeIn($charge);
            if ($chargeId !== null) {
                $this->links->save($orderId, ['captureChargeId' => $chargeId], $context);
            }
            $this->links->addNote($orderId, \sprintf('Captured Pay.com authorization %s (%s).', $holdId, $trigger), $context);

            return $this->settlement->settle($orderId, $trigger, $context);
        });
    }

    /** Cancel the order's authorization; nothing was charged. */
    public function void(string $orderId, Context $context): FinalizeResult
    {
        return $this->lock->synchronized('pay-com-money-' . $orderId, self::LOCK_WAIT_SECONDS, function () use ($orderId, $context): FinalizeResult {
            [$link, $client] = $this->linkAndClient($orderId, $context);
            $holdId = (string) $link->getPaymentId();
            if (!\in_array($link->getPaymentState(), [PaymentState::AUTHORIZED, PaymentState::ON_HOLD], true) || !str_starts_with($holdId, 'hld_')) {
                throw new PaymentActionFailed('This order has no Pay.com authorization to cancel.');
            }

            self::attempt(
                static fn (): array => (new PaymentActions($client))->cancel($holdId, 'void-' . $orderId . '-' . $holdId),
                'Pay.com could not cancel the authorization: '
            );
            $this->links->addNote($orderId, \sprintf('Cancelled Pay.com authorization %s.', $holdId), $context);
            $result = $this->settlement->settle($orderId, 'admin', $context);
            if (\in_array($this->links->forOrder($orderId, $context)?->getPaymentState(), [PaymentState::AUTHORIZED, PaymentState::ON_HOLD], true)) {
                // A cancelled or held order: the Finalizer leaves it as a person decided.
                $this->closeWithoutPayment($orderId, $context);
            }

            return $result;
        });
    }

    /** The order's payment was given back, or never charged: nothing is left to capture or refund. */
    public function closeWithoutPayment(string $orderId, Context $context): void
    {
        $this->links->save($orderId, ['paymentState' => PaymentState::CANCELLED, 'reviewReason' => null, 'reviewPaymentId' => null], $context);
        $order = $this->orders->find($orderId, $context);
        $transaction = $order !== null ? OrderReader::payComTransaction($order) : null;
        if ($transaction !== null) {
            $this->states->moveTo($transaction->getId(), OrderTransactionStates::STATE_CANCELLED, $context, false, (string) $transaction->getStateMachineState()?->getTechnicalName());
        }
    }

    /**
     * Refund part or all of what the order was charged, through the charge that holds the money (a
     * capture's charge for an authorized order). $key tells two refunds of the same amount apart
     * (Shopware's refund id), or, without one, the refunds made before do.
     *
     * @return array{id: string, amount: int, pending: bool} pending: the bank hasn't confirmed it yet
     */
    public function refund(string $orderId, ?int $amount, Context $context, string $source = 'admin', ?string $key = null): array
    {
        return $this->lock->synchronized('pay-com-money-' . $orderId, self::LOCK_WAIT_SECONDS, function () use ($orderId, $amount, $context, $source, $key): array {
            [$link, $client] = $this->linkAndClient($orderId, $context);
            $chargeId = $this->chargeOf($link, $client, $context);
            if ($chargeId === null || !\in_array($link->getPaymentState(), [PaymentState::PAID, PaymentState::REFUNDED, PaymentState::ON_HOLD], true)) {
                throw new PaymentActionFailed('There is no captured Pay.com charge to refund on this order.');
            }
            $order = $this->orders->find($orderId, $context);
            if ($order === null) {
                throw new PaymentActionFailed('The order no longer exists.');
            }
            $charged = self::charged($link, $order);
            $before = $link->refundedAmount();
            $amount ??= $charged - $before;
            if ($amount <= 0 || $before + $amount > $charged) {
                throw new PaymentActionFailed('The refund is more than what is left to refund.');
            }

            $sendKey = $key !== null ? 'sw-refund-' . $key : \sprintf('sw-refund-%s-%s-%d-%d', $orderId, $chargeId, $amount, $before);
            $refund = self::attempt(
                static fn (): array => (new PaymentActions($client))->refund($chargeId, $amount, null, $sendKey, ['order_id' => $orderId, 'order_number' => (string) $order->getOrderNumber()]),
                'Pay.com could not refund the payment: '
            );
            $id = isset($refund['id']) && \is_string($refund['id']) && $refund['id'] !== '' ? $refund['id'] : $chargeId . '-refund-' . $before;
            $status = PaymentActions::isPending($refund) ? 'pending' : 'succeeded';
            $this->record($link, $id, $amount, $source, $context, $status, $key);
            $total = \sprintf('%s %s', Money::fromMinorUnits($amount, OrderReader::currency($order)), strtoupper(OrderReader::currency($order)));
            $this->links->addNote($orderId, $status === 'pending'
                ? \sprintf('Refund pending at the bank: %s through Pay.com (%s).', $total, $id)
                : \sprintf('Refunded %s through Pay.com (%s).', $total, $id), $context);

            return ['id' => $id, 'amount' => $amount, 'pending' => $status === 'pending'];
        });
    }

    /** What the order's payment charged: never today's total, which the merchant can edit. */
    public static function charged(OrderLinkEntity $link, OrderEntity $order): int
    {
        return $link->getChargedAmount() ?? $link->getAcceptedAmount() ?? OrderReader::amount($order);
    }

    /**
     * One request to Pay.com, with a failure the merchant can read. A lost answer is neither done nor
     * failed: the same action, sent again, finds what became of it.
     *
     * @template T
     *
     * @param \Closure(): T $request
     *
     * @return T
     */
    public static function attempt(\Closure $request, string $failed): mixed
    {
        try {
            return $request();
        } catch (UnknownOutcomeException $e) {
            throw new PaymentActionFailed($e->getMessage(), 0, $e);
        } catch (TransportException $e) {
            throw new PaymentActionFailed(PaymentActionFailed::NO_ANSWER, 0, $e);
        } catch (ApiException $e) {
            throw new PaymentActionFailed($e->isSameKeyRetryable() ? PaymentActionFailed::NO_ANSWER : $failed . Redact::text($e->getMessage()), 0, $e);
        }
    }

    /**
     * Keep a refund on the link (once per id) and move the transaction to refunded or partly refunded.
     *
     * @param string $status succeeded, or pending at the bank
     */
    public function record(OrderLinkEntity $link, string $refundId, int $amount, string $source, Context $context, string $status = 'succeeded', ?string $shopwareRefundId = null): void
    {
        $refunds = $link->getRefunds();
        foreach ($refunds as $known) {
            if ($known['id'] === $refundId) {
                return;
            }
        }
        $refunds[] = ['id' => $refundId, 'amount' => $amount, 'source' => $source, 'at' => (new \DateTimeImmutable())->format(\DATE_ATOM), 'status' => $status]
            + ($shopwareRefundId !== null ? ['shopwareRefundId' => $shopwareRefundId] : []);
        $link->setRefunds($refunds);
        $order = $this->orders->find($link->getOrderId(), $context);
        $full = $order !== null && $link->refundedAmount() >= self::charged($link, $order);
        $fields = ['refunds' => $refunds];
        if ($full) {
            $fields += ['paymentState' => PaymentState::REFUNDED, 'reviewReason' => null, 'reviewPaymentId' => null];
        } elseif ($link->getPaymentState() !== PaymentState::ON_HOLD) {
            // It answers an earlier refund that failed.
            $fields['reviewReason'] = null;
        }
        $this->links->save($link->getOrderId(), $fields, $context);
        $transaction = $order !== null ? OrderReader::payComTransaction($order) : null;
        if ($transaction !== null) {
            $this->states->moveTo(
                $transaction->getId(),
                $full ? OrderTransactionStates::STATE_REFUNDED : OrderTransactionStates::STATE_PARTIALLY_REFUNDED,
                $context,
                false,
                (string) $transaction->getStateMachineState()?->getTechnicalName()
            );
        }
    }

    /** The charge that holds the order's money: its charge, or the charge its authorization's capture became. */
    public function chargeOf(OrderLinkEntity $link, Client $client, Context $context): ?string
    {
        foreach ([$link->getCaptureChargeId(), $link->getRenewalChargeId(), $link->getPaymentId()] as $candidate) {
            // A second payment that was given back isn't the order's money.
            if (\is_string($candidate) && str_starts_with($candidate, 'chrg_') && !\in_array($candidate, $link->getVoidedPaymentIds(), true)) {
                return $candidate;
            }
        }
        $holdId = (string) $link->getPaymentId();
        if (!str_starts_with($holdId, 'hld_')) {
            return null;
        }

        try {
            // Captured in Pay.com's dashboard: the hold names the charge it became. Read once, kept.
            $chargeId = self::chargeIn($client->getHold($holdId));
        } catch (ApiException|TransportException $e) {
            $this->logger->warning('Could not read a captured Pay.com hold', ['order_id' => $link->getOrderId(), 'error' => $e->getMessage()]);

            return null;
        }
        if ($chargeId !== null) {
            $this->links->save($link->getOrderId(), ['captureChargeId' => $chargeId], $context);
        }

        return $chargeId;
    }

    /**
     * @return array{OrderLinkEntity, Client}
     */
    public function linkAndClient(string $orderId, Context $context): array
    {
        $link = $this->links->forOrder($orderId, $context);
        $client = $link !== null ? $this->settlement->clientFor($link) : null;
        if ($link === null || $client === null) {
            throw new PaymentActionFailed('This order has no Pay.com payment this shop can reach.');
        }

        return [$link, $client];
    }

    /**
     * The charge id in a capture's answer or a hold: `id` of a charge, or the hold's `charge` / `charges`.
     *
     * @param array<string, mixed> $object
     */
    public static function chargeIn(array $object): ?string
    {
        $candidates = [$object['id'] ?? null, $object['charge'] ?? null];
        $charges = $object['charges']['data'] ?? $object['charges'] ?? [];
        foreach (\is_array($charges) ? $charges : [] as $charge) {
            $candidates[] = \is_array($charge) ? ($charge['id'] ?? null) : $charge;
        }
        foreach ($candidates as $candidate) {
            if (\is_string($candidate) && str_starts_with($candidate, 'chrg_')) {
                return $candidate;
            }
        }

        return null;
    }
}
