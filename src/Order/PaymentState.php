<?php

declare(strict_types=1);

namespace PayCom\Shopware\Order;

/** What the Finalizer last decided for an order (pay_com_order_link.payment_state). */
final class PaymentState
{
    public const PENDING = 'pending';
    public const PROCESSING = 'processing';
    public const AUTHORIZED = 'authorized';
    public const PAID = 'paid';
    public const ON_HOLD = 'on_hold';
    public const FAILED = 'failed';
    public const CANCELLED = 'cancelled';
    public const REFUNDED = 'refunded';

    /** The order holds a payment. */
    public const HOLDING = [self::PROCESSING, self::AUTHORIZED, self::PAID, self::ON_HOLD];
}
