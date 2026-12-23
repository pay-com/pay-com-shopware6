<?php

declare(strict_types=1);

namespace PayCom\Shopware\Order;

use PayCom\Shopware\Vendor\Commerce\Api\Client;
use PayCom\Shopware\Vendor\Commerce\Api\PaymentActions;
use PayCom\Shopware\Vendor\Commerce\Support\Lock;
use PayCom\Shopware\Vendor\Commerce\Support\Money;
use PayCom\Shopware\Entity\OrderLink\OrderLinkEntity;
use PayCom\Shopware\Support\Logger;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransactionCaptureRefund\OrderTransactionCaptureRefundStateHandler;
use Shopware\Core\Framework\Context;

/**
 * What becomes of refunds after they were asked for. Refunds made outside the shop (Pay.com's
 * dashboard) reach the order: on a refund event, the order's charge is read and whatever Pay.com
 * refunded beyond what the order knows is booked as a refund (refunded or partly refunded), with a
 * note. A refund that was pending at the bank is completed, or, when the bank refused it, taken back:
 * the order is paid again and flagged, once. Charges the plugin gave back itself (late or duplicate
 * payments) are never booked as the order's refunds, but a failed one is flagged too. It waits for a
 * refund the shop is making itself (the same per-order lock), so that refund's own event never books
 * it twice.
 */
class RefundSync
{
    public function __construct(
        private readonly Settlement $settlement,
        private readonly Payments $payments,
        private readonly LinkRepository $links,
        private readonly OrderReader $orders,
        private readonly Lock $lock,
        private readonly TransactionStates $states,
        private readonly OrderTransactionCaptureRefundStateHandler $refundStates,
        private readonly Logger $logger,
    ) {
    }

    public function sync(OrderLinkEntity $link, string $chargeId, ?string $refundId, Context $context): void
    {
        $this->locked($link, $context, function (OrderLinkEntity $link, Client $client) use ($chargeId, $refundId, $context): void {
            if (\in_array($chargeId, $link->getVoidedPaymentIds(), true) || $this->payments->chargeOf($link, $client, $context) !== $chargeId) {
                return;
            }
            if ($refundId !== null) {
                $this->complete($link, $refundId, $context);
            }
            $this->book($link, $client->getCharge($chargeId), $chargeId, $context);
        });
    }

    /** A refund Pay.com accepted and the bank refused later: the customer didn't get the money. */
    public function failed(OrderLinkEntity $link, string $refundId, Context $context): void
    {
        $this->locked($link, $context, function (OrderLinkEntity $link, Client $client) use ($refundId, $context): void {
            $refund = $client->getRefund($refundId);
            if (!PaymentActions::isFailed($refund)) {
                return;
            }
            $amount = (int) ($refund['amount'] ?? 0);
            $chargeId = \is_string($refund['charge'] ?? null) ? $refund['charge'] : '';
            $automatic = \in_array($chargeId, $link->getVoidedPaymentIds(), true);
            if (!$automatic && $this->payments->chargeOf($link, $client, $context) !== $chargeId) {
                return;
            }

            $refunds = $link->getRefunds();
            $failed = null;
            foreach ($refunds as $i => $known) {
                if ($known['id'] === $refundId) {
                    if (($known['status'] ?? '') === 'failed') {
                        return;
                    }
                    $failed = $i;
                    break;
                }
                // Booked from its charge, before the event that names it.
                if ($failed === null && str_starts_with($known['id'], 'dashboard-') && $known['amount'] === $amount && ($known['status'] ?? '') !== 'failed') {
                    $failed = $i;
                }
            }
            $entry = $failed !== null
                ? ['id' => $refundId, 'status' => 'failed'] + $refunds[$failed]
                : ['id' => $refundId, 'status' => 'failed', 'amount' => $amount, 'source' => $automatic ? 'automatic' : 'dashboard', 'at' => (new \DateTimeImmutable())->format(\DATE_ATOM)];
            $refunds[$failed ?? \count($refunds)] = $entry;
            $link->setRefunds($refunds);

            $why = \sprintf(
                'The refund of %s (%s) failed at the bank: the customer did not get the money. Refund it again in the Pay.com dashboard, or pay the customer another way.',
                $this->total($link, $amount, (string) ($refund['currency'] ?? ''), $context),
                $refundId
            );
            $held = $link->getPaymentState() === PaymentState::ON_HOLD ? (string) $link->getReviewReason() . ' ' : '';
            $fields = ['refunds' => $refunds, 'reviewReason' => $held . $why];
            if (!$automatic && $link->getPaymentState() === PaymentState::REFUNDED) {
                $fields['paymentState'] = PaymentState::PAID;
            }
            $this->links->save($link->getOrderId(), $fields, $context);
            $this->links->addNote($link->getOrderId(), $why, $context);
            if (!$automatic && $failed !== null) {
                $this->takeBack($link, $context);
            }
            $this->shopwareRefund($entry['shopwareRefundId'] ?? null, 'fail', $context);
        });
    }

    /** The money of a refund that was pending at the bank arrived. */
    private function complete(OrderLinkEntity $link, string $refundId, Context $context): void
    {
        $refunds = $link->getRefunds();
        foreach ($refunds as $i => $known) {
            if ($known['id'] === $refundId && ($known['status'] ?? '') === 'pending') {
                $refunds[$i]['status'] = 'succeeded';
                $link->setRefunds($refunds);
                $this->links->save($link->getOrderId(), ['refunds' => $refunds], $context);
                $this->links->addNote($link->getOrderId(), \sprintf('The refund %s went through.', $refundId), $context);
                $this->shopwareRefund($known['shopwareRefundId'] ?? null, 'complete', $context);
            }
        }
    }

    /**
     * What Pay.com refunded beyond what the order knows, each refund under its own id when the charge
     * lists it: a refund the shop asked for whose answer was lost is the same one when it is tried again.
     *
     * @param array<string, mixed> $charge
     */
    private function book(OrderLinkEntity $link, array $charge, string $chargeId, Context $context): void
    {
        $refunded = isset($charge['amount_refunded']) ? (int) $charge['amount_refunded'] : 0;
        $left = $refunded - $link->refundedAmount();
        if ($left <= 0) {
            return;
        }
        $currency = (string) ($charge['currency'] ?? '');
        $listed = $charge['refunds']['data'] ?? [];
        $known = array_column($link->getRefunds(), 'id');
        foreach (\is_array($listed) ? $listed : [] as $refund) {
            $id = \is_array($refund) && \is_string($refund['id'] ?? null) ? $refund['id'] : '';
            $amount = \is_array($refund) ? (int) ($refund['amount'] ?? 0) : 0;
            if ($id === '' || $amount <= 0 || $amount > $left || \in_array($id, $known, true) || ($refund['status'] ?? 'succeeded') !== 'succeeded') {
                continue;
            }
            $this->bookOne($link, $id, $amount, $currency, $context);
            $left -= $amount;
        }
        if ($left > 0) {
            $this->bookOne($link, \sprintf('dashboard-%s-%d', $chargeId, $refunded), $left, $currency, $context);
        }
    }

    private function bookOne(OrderLinkEntity $link, string $refundId, int $amount, string $currency, Context $context): void
    {
        $this->payments->record($link, $refundId, $amount, 'dashboard', $context);
        $this->links->addNote($link->getOrderId(), \sprintf('Refunded %s in Pay.com\'s dashboard.', $this->total($link, $amount, $currency, $context)), $context);
    }

    /** The transaction goes back to paid, or partly refunded, without telling the customer they paid again. */
    private function takeBack(OrderLinkEntity $link, Context $context): void
    {
        $order = $this->orders->find($link->getOrderId(), $context);
        $transaction = $order !== null ? OrderReader::payComTransaction($order) : null;
        $current = (string) $transaction?->getStateMachineState()?->getTechnicalName();
        if ($transaction === null || !\in_array($current, [OrderTransactionStates::STATE_REFUNDED, OrderTransactionStates::STATE_PARTIALLY_REFUNDED], true)) {
            return;
        }
        $partly = $link->refundedAmount() > 0;
        if ($partly && $current === OrderTransactionStates::STATE_PARTIALLY_REFUNDED) {
            return;
        }
        $this->states->moveSilently($transaction->getId(), OrderTransactionStates::STATE_PAID, $context, $current);
        if ($partly) {
            $this->states->moveSilently($transaction->getId(), OrderTransactionStates::STATE_PARTIALLY_REFUNDED, $context, OrderTransactionStates::STATE_PAID);
        }
    }

    /** Shopware's own refund (return management), which waited for the bank with ours. */
    private function shopwareRefund(?string $id, string $action, Context $context): void
    {
        if ($id === null) {
            return;
        }

        try {
            $action === 'fail' ? $this->refundStates->fail($id, $context) : $this->refundStates->complete($id, $context);
        } catch (\Throwable $e) {
            // Someone closed it by hand: the order's note says what happened.
            $this->logger->info('Shopware\'s refund could not follow Pay.com\'s', ['refund_id' => $id, 'error' => $e->getMessage()]);
        }
    }

    private function total(OrderLinkEntity $link, int $amount, string $currency, Context $context): string
    {
        if ($currency === '') {
            $order = $this->orders->find($link->getOrderId(), $context);
            $currency = $order !== null ? OrderReader::currency($order) : '';
        }

        return Money::fromMinorUnits($amount, $currency) . ' ' . strtoupper($currency);
    }

    /**
     * @param \Closure(OrderLinkEntity, Client): void $do
     */
    private function locked(OrderLinkEntity $link, Context $context, \Closure $do): void
    {
        $this->lock->synchronized('pay-com-money-' . $link->getOrderId(), 10, function () use ($link, $context, $do): void {
            $fresh = $this->links->forOrder($link->getOrderId(), $context);
            $client = $fresh !== null ? $this->settlement->clientFor($fresh) : null;
            if ($fresh !== null && $client !== null) {
                $do($fresh, $client);
            }
        });
    }
}
