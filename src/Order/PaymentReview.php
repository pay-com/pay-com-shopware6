<?php

declare(strict_types=1);

namespace PayCom\Shopware\Order;

use PayCom\Shopware\Vendor\Commerce\Api\Client;
use PayCom\Shopware\Vendor\Commerce\Api\PaymentActions;
use PayCom\Shopware\Vendor\Commerce\Model\PaymentSession;
use PayCom\Shopware\Vendor\Commerce\Support\Lock;
use PayCom\Shopware\Entity\OrderLink\OrderLinkEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Framework\Context;

/**
 * Accept or Deny an order held for review (amount or currency mismatch, refunded at Pay.com first, a
 * dispute, a late or second payment that couldn't be given back). Both read the payment from the API
 * first: the order's session and its charge or hold, or a renewal's charge; nothing comes from the
 * browser.
 *
 * Accept takes the payment as it is: a captured charge pays the order, an open hold authorizes it
 * (capture later), a pending charge waits for its funds. The accepted amount and currency are kept,
 * so a later finalize never holds the order again for the difference. Deny gives the money back
 * (refunds the charge, or cancels the hold) and cancels the payment, unless the order has another
 * payment of its own, which stays.
 */
class PaymentReview
{
    public function __construct(
        private readonly Payments $payments,
        private readonly Settlement $settlement,
        private readonly LinkRepository $links,
        private readonly OrderReader $orders,
        private readonly Lock $lock,
    ) {
    }

    public function accept(string $orderId, Context $context): string
    {
        return $this->lock->synchronized('pay-com-money-' . $orderId, 10, function () use ($orderId, $context): string {
            [$link, $client] = $this->held($orderId, $context);
            $payment = $this->reviewed($link, $client);
            if ($payment === null) {
                throw new PaymentActionFailed('Pay.com has no payment to accept for this order.');
            }
            if (self::hasOtherPayment($link, $payment['ids'])) {
                throw new PaymentActionFailed('The order already has another payment. Deny this one to give it back.');
            }
            $status = $payment['status'];
            if (!\in_array($status, $payment['hold'] ? ['requires_capture', 'succeeded'] : ['succeeded', 'succeeded_partially', 'pending'], true)) {
                throw new PaymentActionFailed('The payment can no longer be accepted (' . $status . ').');
            }
            $this->links->save($orderId, ['acceptedAmount' => $payment['amount'], 'acceptedCurrency' => $payment['currency']], $context);
            $order = $this->orders->find($orderId, $context);
            $fresh = $this->links->forOrder($orderId, $context);
            if ($order === null || $fresh === null) {
                throw new PaymentActionFailed('The order no longer exists.');
            }
            $snapshot = OrderGateway::snapshot($order, $fresh);
            $gateway = $this->settlement->gateway($context);
            $paymentId = $payment['ids'][0];
            match ($status) {
                'requires_capture' => $gateway->markAuthorized($snapshot, $paymentId, $payment['session']),
                'pending' => $gateway->markProcessing($snapshot, $paymentId, $payment['session']),
                default => $gateway->markPaid($snapshot, $paymentId, $payment['session']),
            };
            if ($payment['disputed']) {
                // The dispute they decided on stays open at Pay.com: it doesn't hold the order again.
                $this->links->save($orderId, ['reviewPaymentId' => $paymentId], $context);
            }
            $this->links->addNote($orderId, 'Accepted the Pay.com payment as it is.', $context);

            return 'The payment was accepted.';
        });
    }

    public function deny(string $orderId, Context $context): string
    {
        return $this->lock->synchronized('pay-com-money-' . $orderId, 10, function () use ($orderId, $context): string {
            [$link, $client] = $this->held($orderId, $context);
            $payment = $this->reviewed($link, $client);
            if ($payment === null) {
                $this->payments->closeWithoutPayment($orderId, $context);
                $this->links->addNote($orderId, 'Denied: Pay.com has no payment to give back for this order.', $context);

                return 'The payment was cancelled; there was nothing to give back.';
            }
            $note = $this->giveBack($orderId, (string) $link->getReference(), $payment, $client);
            $this->links->save($orderId, ['voidedPaymentIds' => array_values(array_unique([...$link->getVoidedPaymentIds(), ...$payment['ids']]))], $context);
            if (self::hasOtherPayment($link, $payment['ids'])) {
                $this->links->save($orderId, ['paymentState' => $this->ownState($orderId, $context), 'reviewReason' => null, 'reviewPaymentId' => null], $context);
            } else {
                $this->payments->closeWithoutPayment($orderId, $context);
            }
            $this->links->addNote($orderId, $note, $context);

            return 'The payment was given back.';
        });
    }

    /**
     * @param array{ids: non-empty-list<string>, hold: bool, status: string, chargeId: ?string, remaining: ?int, refunded: bool} $payment
     */
    private function giveBack(string $orderId, string $reference, array $payment, Client $client): string
    {
        $actions = new PaymentActions($client);
        $chargeId = $payment['chargeId'];
        if ($payment['hold'] && $chargeId === null) {
            $holdId = $payment['ids'][0];
            Payments::attempt(static fn (): array => $actions->cancel($holdId, 'deny-' . $orderId . '-' . $holdId), 'Pay.com could not give the payment back: ');

            return \sprintf('Denied: cancelled Pay.com hold %s.', $holdId);
        }
        $chargeId ??= $payment['ids'][0];
        if ($payment['refunded']) {
            return \sprintf('Denied: Pay.com charge %s was refunded already.', $chargeId);
        }
        $refund = Payments::attempt(
            static fn (): array => $actions->refund($chargeId, $payment['remaining'], 'deny-' . $reference, 'deny-' . $orderId . '-' . $chargeId, ['order_id' => $orderId, 'reason' => 'denied']),
            'Pay.com could not give the payment back: '
        );

        return PaymentActions::isPending($refund)
            ? \sprintf('Denied: refund pending at the bank for Pay.com charge %s.', $chargeId)
            : \sprintf('Denied: refunded Pay.com charge %s.', $chargeId);
    }

    /**
     * @return array{OrderLinkEntity, Client}
     */
    private function held(string $orderId, Context $context): array
    {
        [$link, $client] = $this->payments->linkAndClient($orderId, $context);
        if ($link->getPaymentState() !== PaymentState::ON_HOLD) {
            throw new PaymentActionFailed('This order is not held for review.');
        }

        return [$link, $client];
    }

    /**
     * The payment that waits for the decision, as the API has it now: the ids it can be recorded under
     * (the first is the one the order keeps), its status and amount, and the charge that holds its money.
     *
     * @return array{ids: non-empty-list<string>, hold: bool, status: string, amount: int, currency: string, chargeId: ?string, remaining: ?int, refunded: bool, disputed: bool, session: ?PaymentSession}|null
     */
    private function reviewed(OrderLinkEntity $link, Client $client): ?array
    {
        $ask = 'Pay.com could not be asked about the payment: ';
        $sessionId = (string) $link->getSessionId();
        $session = $sessionId !== '' ? Payments::attempt(static fn (): PaymentSession => $client->getPaymentSession($sessionId), $ask) : null;
        $review = $link->getReviewPaymentId();
        if ($review !== null && $session !== null && !\in_array($review, [$session->holdId, $session->chargeId], true)) {
            // It was paid on a session the order had before, or by a renewal's charge.
            $session = null;
        }
        $review ??= $link->getRenewalChargeId();
        $holdId = $session !== null ? $session->holdId : (str_starts_with((string) $review, 'hld_') ? $review : null);
        $chargeId = $session !== null ? $session->chargeId : ($holdId === null ? $review : null);
        if ($holdId === null && $chargeId === null) {
            return null;
        }

        $hold = $holdId !== null ? Payments::attempt(static fn (): array => $client->getHold($holdId), $ask) : null;
        $chargeId ??= $hold !== null ? Payments::chargeIn($hold) : null;
        $charge = $chargeId !== null ? Payments::attempt(static fn (): array => $client->getCharge($chargeId), $ask) : null;
        $charged = isset($charge['amount']) ? (int) $charge['amount'] : null;
        $refunded = (int) ($charge['amount_refunded'] ?? 0);
        $status = (string) (($hold ?? $charge)['status'] ?? '');

        return [
            'ids' => $holdId === null ? [(string) $chargeId] : ($chargeId === null ? [$holdId] : [$holdId, $chargeId]),
            'hold' => $hold !== null,
            'status' => !empty($hold['canceled']) ? 'canceled' : $status,
            // What was charged or held, which can be less than the session's amount: a part was approved, or captured.
            'amount' => $charged ?? (isset($hold['amount']) ? (int) $hold['amount'] : null) ?? $session->amount ?? 0,
            'currency' => strtolower($session !== null ? $session->currency : (string) ($charge['currency'] ?? '')),
            'chargeId' => $chargeId,
            'remaining' => $charged !== null && $refunded > 0 ? max(0, $charged - $refunded) : null,
            'refunded' => !empty($charge['refunded']) || ($charged !== null && $refunded >= $charged && $refunded > 0),
            'disputed' => !empty($charge['disputed']),
            'session' => $session,
        ];
    }

    /**
     * @param list<string> $reviewed
     */
    private static function hasOtherPayment(OrderLinkEntity $link, array $reviewed): bool
    {
        $own = (string) $link->getPaymentId();

        return $own !== '' && !\in_array($own, $reviewed, true);
    }

    /** The state of the order's own payment, which its transaction kept while another one was reviewed. */
    private function ownState(string $orderId, Context $context): string
    {
        $order = $this->orders->find($orderId, $context);
        $transaction = $order !== null ? OrderReader::payComTransaction($order) : null;

        return match ($transaction?->getStateMachineState()?->getTechnicalName()) {
            OrderTransactionStates::STATE_AUTHORIZED => PaymentState::AUTHORIZED,
            OrderTransactionStates::STATE_IN_PROGRESS => PaymentState::PROCESSING,
            OrderTransactionStates::STATE_REFUNDED => PaymentState::REFUNDED,
            default => PaymentState::PAID,
        };
    }
}
