<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Order;

use PayCom\Shopware\Vendor\Commerce\Model\PaymentSession;
/**
 * Implemented by each platform. Every mark* call must be safe to repeat, persist the payment
 * id on the order, and add an order note. $session is the payment session as the API returned
 * it, or null when the order was paid by a charge the shop created server to server (a renewal). It can
 * be a session the order had before its current one: record it as the order's session.
 */
interface OrderGateway
{
    /** Re-read the order. Called inside the finalize lock so decisions use current state. */
    public function reload(OrderSnapshot $order): OrderSnapshot;
    public function markPaid(OrderSnapshot $order, string $paymentId, ?PaymentSession $session): void;
    /** Funds not yet confirmed (ACH, SEPA): reserve stock, don't ship. */
    public function markProcessing(OrderSnapshot $order, string $chargeId, ?PaymentSession $session): void;
    /** Hold placed; capture later from the admin or on fulfilment. */
    public function markAuthorized(OrderSnapshot $order, string $holdId, ?PaymentSession $session): void;
    /**
     * The payment failed: a pending order, an authorization that ended, or an order that was waiting
     * for its funds (markProcessing) and won't get them, whose stock goes back.
     */
    public function markFailed(OrderSnapshot $order, string $reason): void;
    /**
     * Put the order on hold for a person to check. Never captures or ships. Record $paymentId apart
     * from the order's own payment id, and return it as OrderSnapshot::$reviewPaymentId. markPaid()
     * and markAuthorized() clear it. When a person accepts the payment, make it the order's own payment,
     * and clear it here, unless the charge reads "disputed" then: keep it in that case, so that the
     * dispute they decided on isn't raised again. When a person cancels
     * the order, give the payment back, as when they deny it: finalize() leaves it to them.
     *
     * @param string|null $paymentId the chrg_… or hld_… to check.
     */
    public function markNeedsReview(OrderSnapshot $order, string $reason, ?string $paymentId = null): void;
    /** Record that $paymentId was refunded or cancelled because the order was already closed. */
    public function recordVoid(OrderSnapshot $order, string $paymentId, string $note): void;
    public function addNote(OrderSnapshot $order, string $note): void;
    /**
     * Persist the charge the shop created server to server for this order (OrderSnapshot::$chargeId),
     * before it is finalized, so the webhook and the reconciler find it too.
     */
    public function recordCharge(OrderSnapshot $order, string $chargeId): void;
}
