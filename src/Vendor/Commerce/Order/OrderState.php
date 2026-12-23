<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Order;

/**
 * Platform-neutral order payment states. Each platform maps its own statuses onto these
 * (for WooCommerce: pending/checkout-draft -> PENDING, processing/completed -> PAID, …).
 */
final class OrderState
{
    public const PENDING = 'pending';
    public const PROCESSING = 'processing';
    public const AUTHORIZED = 'authorized';
    public const PAID = 'paid';
    public const ON_HOLD = 'on_hold';
    public const FAILED = 'failed';
    public const CANCELLED = 'cancelled';
    public const REFUNDED = 'refunded';
    /** States in which a successful payment is unexpected and must be voided. */
    public const CLOSED = [self::FAILED, self::CANCELLED, self::REFUNDED];
    /** States that already hold a payment. */
    public const SETTLED = [self::PROCESSING, self::AUTHORIZED, self::PAID];
}
