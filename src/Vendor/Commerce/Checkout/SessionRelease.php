<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Checkout;

/**
 * What Client::releasePaymentSession() found when it made sure nothing can be paid on a session any
 * more, for example before its order gets another session or is cancelled.
 */
final class SessionRelease
{
    /**
     * Nothing was paid on it, and no payment can start: blocked, failed, expired or unknown to Pay.com.
     * One the shopper left unfinished at their bank or wallet could still arrive, rarely: pass the
     * session id of every webhook to Finalizer::finalize(), which takes the payment or gives it back.
     */
    public const RELEASED = 'released';
    /**
     * A bank payment on it is waiting for its funds, which can take days. The session still reads
     * "open". Keep it and the order; never let the shopper pay again meanwhile.
     */
    public const IN_PROGRESS = 'in_progress';
    /** It took a payment: finalize its order. */
    public const COMPLETED = 'completed';
}
