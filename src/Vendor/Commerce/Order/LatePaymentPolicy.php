<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Order;

/**
 * Optional, for an OrderGateway: what to do with a payment that completed on the order's own
 * session (or charge) after the order failed or was cancelled.
 *
 * Without it, Finalizer refunds the charge or cancels the hold, as it always did. With it, the
 * platform decides: take the payment (reopen the order, so the finalizer settles it), give it back
 * (void), or keep it for a person to check (review). A payment for a refunded order, or a second
 * payment for an order already paid, is always given back.
 */
interface LatePaymentPolicy
{
    /** The platform moved the order back to pending: the finalizer settles it with the payment. */
    public const REOPEN = 'reopen';
    /** Refund the charge or cancel the hold. */
    public const VOID = 'void';
    /** Keep the money and put the order on hold for review. Nothing is captured or shipped. */
    public const REVIEW = 'review';
    /**
     * Called inside the finalize lock, only for an order in OrderState::FAILED or
     * OrderState::CANCELLED. Return REOPEN only after the order is pending again.
     *
     * @param string $paymentId the chrg_… or hld_… that completed.
     * @return string one of REOPEN, VOID or REVIEW.
     */
    public function latePayment(OrderSnapshot $order, string $paymentId): string;
}
