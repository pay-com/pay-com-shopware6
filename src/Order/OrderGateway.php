<?php

declare(strict_types=1);

namespace PayCom\Shopware\Order;

use PayCom\Shopware\Vendor\Commerce\Model\PaymentSession;
use PayCom\Shopware\Vendor\Commerce\Order\LatePaymentPolicy;
use PayCom\Shopware\Vendor\Commerce\Order\OrderGateway as CoreOrderGateway;
use PayCom\Shopware\Vendor\Commerce\Order\OrderSnapshot;
use PayCom\Shopware\Vendor\Commerce\Order\OrderState;
use PayCom\Shopware\Entity\OrderLink\OrderLinkEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\OrderStates;
use Shopware\Core\Framework\Context;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * commerce-core's OrderGateway on Shopware: the Finalizer's decisions become order transaction states,
 * and only through here (never from the browser).
 *
 * | Finalizer       | order_transaction                                                         |
 * | --------------- | ------------------------------------------------------------------------- |
 * | paid            | paid                                                                      |
 * | processing      | in_progress (funds pending: ACH, SEPA)                                    |
 * | authorized      | authorized                                                                |
 * | failed          | failed; cancelled for an authorization that expired or was cancelled      |
 * | needs review    | unconfirmed; chargeback for a paid order whose charge is disputed;        |
 * |                 | unchanged when it is about another payment than the one the order has     |
 * | voided          | unchanged, with a note                                                    |
 *
 * A late payment for a failed transaction of an order that isn't cancelled reopens the transaction
 * (LatePaymentPolicy), so the payment is taken; a cancelled order's late payment is given back.
 */
class OrderGateway implements CoreOrderGateway, LatePaymentPolicy
{
    /** The Finalizer's reason for a session nobody tried to pay on before it ended. */
    private const RAN_OUT_OF_TIME = 'The time to pay ran out.';

    private const REVIEWED = ['reviewReason' => null, 'reviewPaymentId' => null];

    /** What the plugin recorded, which stands whatever the transaction shows (a shop's own workflow can move it). */
    private const RECORDED = [
        PaymentState::PAID => OrderState::PAID,
        PaymentState::REFUNDED => OrderState::REFUNDED,
        PaymentState::AUTHORIZED => OrderState::AUTHORIZED,
        PaymentState::PROCESSING => OrderState::PROCESSING,
    ];

    public function __construct(
        private readonly OrderReader $orders,
        private readonly LinkRepository $links,
        private readonly TransactionStates $states,
        private readonly EventDispatcherInterface $events,
        private readonly Context $context,
    ) {
    }

    public function reload(OrderSnapshot $order): OrderSnapshot
    {
        $entity = $this->order($order->id);
        $link = $this->links->forOrder($order->id, $this->context);
        if ($link === null) {
            throw new \RuntimeException('The order has no Pay.com payment.');
        }

        return self::snapshot($entity, $link);
    }

    public static function snapshot(OrderEntity $order, OrderLinkEntity $link): OrderSnapshot
    {
        $currency = OrderReader::currency($order);
        $amount = OrderReader::amount($order);
        if ($link->getAcceptedAmount() !== null && $link->getAcceptedCurrency() !== null) {
            // The merchant accepted the payment as it was: never held again for the difference.
            $amount = $link->getAcceptedAmount();
            $currency = $link->getAcceptedCurrency();
        }

        return new OrderSnapshot(
            $order->getId(),
            (string) $link->getReference(),
            $amount,
            $currency,
            self::state($order, $link),
            $link->getSessionId(),
            $link->getPaymentId(),
            $link->getVoidedPaymentIds(),
            $link->getRenewalChargeId(),
            null,
            $link->getCustomerReference(),
            $link->getReviewPaymentId()
        );
    }

    /** The payment state the plugin recorded, then Shopware's order and transaction states, as commerce-core's OrderState. */
    public static function state(OrderEntity $order, ?OrderLinkEntity $link): string
    {
        if ($order->getStateMachineState()?->getTechnicalName() === OrderStates::STATE_CANCELLED) {
            return OrderState::CANCELLED;
        }
        $transaction = OrderReader::transaction($order);
        if ($transaction === null) {
            return OrderState::PENDING;
        }
        $state = (string) $transaction->getStateMachineState()?->getTechnicalName();
        if (!OrderReader::isPayCom($transaction)) {
            // Paid another way since (the shopper changed the payment method): any Pay.com money is late.
            return \in_array($state, [OrderTransactionStates::STATE_PAID, OrderTransactionStates::STATE_PARTIALLY_PAID], true)
                ? OrderState::PAID
                : OrderState::CANCELLED;
        }

        // On hold for a person, or closed in Shopware: that is a decision of its own.
        $decided = match ($state) {
            OrderTransactionStates::STATE_UNCONFIRMED, OrderTransactionStates::STATE_CHARGEBACK => OrderState::ON_HOLD,
            OrderTransactionStates::STATE_REFUNDED => OrderState::REFUNDED,
            OrderTransactionStates::STATE_FAILED => OrderState::FAILED,
            OrderTransactionStates::STATE_CANCELLED => OrderState::CANCELLED,
            default => null,
        };

        return $decided ?? self::RECORDED[$link?->getPaymentState() ?? ''] ?? match ($state) {
            OrderTransactionStates::STATE_AUTHORIZED => OrderState::AUTHORIZED,
            OrderTransactionStates::STATE_PAID,
            OrderTransactionStates::STATE_PARTIALLY_PAID,
            OrderTransactionStates::STATE_PARTIALLY_REFUNDED => OrderState::PAID,
            default => OrderState::PENDING,
        };
    }

    public function markPaid(OrderSnapshot $order, string $paymentId, ?PaymentSession $session): void
    {
        $fields = ['paymentState' => PaymentState::PAID, 'paymentId' => $paymentId, 'chargedAmount' => $order->amount] + self::REVIEWED;
        if ($session !== null && $session->holdId !== null && $session->chargeId !== null) {
            $fields['captureChargeId'] = $session->chargeId;
        }
        $this->record($order, OrderTransactionStates::STATE_PAID, $paymentId, $fields, $session, \sprintf('Paid with Pay.com (%s).', $paymentId));
    }

    public function markProcessing(OrderSnapshot $order, string $chargeId, ?PaymentSession $session): void
    {
        $this->record($order, OrderTransactionStates::STATE_IN_PROGRESS, $chargeId, [
            'paymentState' => PaymentState::PROCESSING,
            'paymentId' => $chargeId,
        ] + self::REVIEWED, $session, \sprintf('Pay.com payment %s is waiting for the funds to clear.', $chargeId));
    }

    public function markAuthorized(OrderSnapshot $order, string $holdId, ?PaymentSession $session): void
    {
        $this->record($order, OrderTransactionStates::STATE_AUTHORIZED, $holdId, [
            'paymentState' => PaymentState::AUTHORIZED,
            'paymentId' => $holdId,
        ] + self::REVIEWED, $session, \sprintf('Pay.com authorized the payment (%s). Capture it from the order, or when it ships.', $holdId));
    }

    public function markFailed(OrderSnapshot $order, string $reason): void
    {
        $entity = $this->order($order->id);
        $transaction = OrderReader::payComTransaction($entity);
        if ($transaction !== null) {
            $current = (string) $transaction->getStateMachineState()?->getTechnicalName();
            // Paid never goes back to failed; an authorization that expired or was cancelled cancels the payment.
            $target = $current === OrderTransactionStates::STATE_AUTHORIZED ? OrderTransactionStates::STATE_CANCELLED : OrderTransactionStates::STATE_FAILED;
            if (\in_array($current, [
                OrderTransactionStates::STATE_OPEN,
                OrderTransactionStates::STATE_REMINDED,
                OrderTransactionStates::STATE_IN_PROGRESS,
                OrderTransactionStates::STATE_UNCONFIRMED,
                OrderTransactionStates::STATE_AUTHORIZED,
            ], true)) {
                if ($reason === self::RAN_OUT_OF_TIME) {
                    // Nobody tried to pay: no "your payment failed" mail.
                    $this->states->moveSilently($transaction->getId(), $target, $this->context, $current);
                } else {
                    $this->states->moveTo($transaction->getId(), $target, $this->context, false, $current);
                }
            }
        }
        $this->links->save($order->id, ['paymentState' => PaymentState::FAILED], $this->context);
        $this->links->addNote($order->id, 'Pay.com payment failed: ' . $reason, $this->context);
    }

    public function markNeedsReview(OrderSnapshot $order, string $reason, ?string $paymentId = null): void
    {
        $entity = $this->order($order->id);
        $transaction = OrderReader::payComTransaction($entity);
        // A second payment that couldn't be given back: the order's own payment stands.
        $paidWithOther = \in_array($order->state, OrderState::SETTLED, true)
            && $paymentId !== null
            && $order->paymentId !== null
            && $order->paymentId !== $paymentId;
        if ($transaction !== null && !$paidWithOther) {
            $current = (string) $transaction->getStateMachineState()?->getTechnicalName();
            $target = \in_array($current, [OrderTransactionStates::STATE_PAID, OrderTransactionStates::STATE_PARTIALLY_PAID, OrderTransactionStates::STATE_PARTIALLY_REFUNDED], true)
                ? OrderTransactionStates::STATE_CHARGEBACK
                : OrderTransactionStates::STATE_UNCONFIRMED;
            $this->states->moveTo($transaction->getId(), $target, $this->context, true, $current);
        }
        $this->links->save($order->id, [
            'paymentState' => PaymentState::ON_HOLD,
            'reviewReason' => $reason,
            'reviewPaymentId' => $paymentId,
        ], $this->context);
        $this->links->addNote($order->id, 'Held for review: ' . $reason, $this->context);
    }

    public function recordVoid(OrderSnapshot $order, string $paymentId, string $note): void
    {
        $link = $this->links->forOrder($order->id, $this->context);
        $voided = $link?->getVoidedPaymentIds() ?? [];
        if (!\in_array($paymentId, $voided, true)) {
            $voided[] = $paymentId;
        }
        // An order whose only payment went back has nothing left to wait for.
        $closed = $link?->getPaymentState() === PaymentState::PENDING ? ['paymentState' => PaymentState::CANCELLED] : [];
        $this->links->save($order->id, ['voidedPaymentIds' => $voided] + $closed, $this->context);
        $this->links->addNote($order->id, $note, $this->context);
    }

    public function addNote(OrderSnapshot $order, string $note): void
    {
        $this->links->addNote($order->id, $note, $this->context);
    }

    public function recordCharge(OrderSnapshot $order, string $chargeId): void
    {
        $this->links->save($order->id, ['renewalChargeId' => $chargeId], $this->context);
    }

    public function latePayment(OrderSnapshot $order, string $paymentId): string
    {
        $entity = $this->order($order->id);
        if ($entity->getStateMachineState()?->getTechnicalName() === OrderStates::STATE_CANCELLED) {
            // Its stock and vouchers went back: give the money back.
            return self::VOID;
        }
        $transaction = OrderReader::payComTransaction($entity);
        if ($transaction === null) {
            return self::VOID;
        }
        $current = (string) $transaction->getStateMachineState()?->getTechnicalName();
        if (!\in_array($current, [OrderTransactionStates::STATE_FAILED, OrderTransactionStates::STATE_CANCELLED], true)) {
            return self::VOID;
        }
        if (!$this->states->moveTo($transaction->getId(), OrderTransactionStates::STATE_OPEN, $this->context, false, $current)) {
            return self::REVIEW;
        }
        $this->links->save($order->id, ['paymentState' => PaymentState::PENDING], $this->context);
        $this->links->addNote($order->id, \sprintf('Pay.com payment %s completed after the payment had %s; the payment was reopened to take it.', $paymentId, $current), $this->context);

        return self::REOPEN;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function record(OrderSnapshot $order, string $target, string $paymentId, array $fields, ?PaymentSession $session, string $note): void
    {
        $entity = $this->order($order->id);
        $transaction = OrderReader::payComTransaction($entity);
        if ($transaction !== null) {
            $current = (string) $transaction->getStateMachineState()?->getTechnicalName();
            if (!$this->states->moveTo($transaction->getId(), $target, $this->context, true, $current)) {
                $note .= \sprintf(' Shopware could not move the payment from "%s" to "%s"; check the order.', $current, $target);
            }
            $fields['orderTransactionId'] = $transaction->getId();
        }
        if ($session !== null) {
            // It can be one the order had before its current one.
            $fields['sessionId'] = $session->id;
        }
        $this->links->save($order->id, $fields, $this->context);
        $this->links->addNote($order->id, $note, $this->context);
        $link = $this->links->forOrder($order->id, $this->context);
        $this->events->dispatch(new PaymentRecorded(
            $order->id,
            (string) ($fields['paymentState'] ?? ''),
            $session,
            $entity->getOrderCustomer()?->getCustomerId(),
            $link?->getCustomerReference(),
            $link?->getEnvironment(),
        ));
    }

    private function order(string $orderId): OrderEntity
    {
        $order = $this->orders->find($orderId, $this->context);
        if ($order === null) {
            throw new \RuntimeException('The order no longer exists.');
        }

        return $order;
    }
}
