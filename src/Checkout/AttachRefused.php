<?php

declare(strict_types=1);

namespace PayCom\Shopware\Checkout;

/**
 * The order can't be paid now. The storefront shows the snippet in the shopper's language; the
 * message is the Store API's English answer.
 */
class AttachRefused extends \RuntimeException
{
    private const IN_PROGRESS = 'payCom.checkout.inProgress';

    public function __construct(public readonly string $snippet, string $message)
    {
        parent::__construct($message);
    }

    /** A payment for the order is being processed: a card right now, or a bank payment for days. */
    public static function inProgress(): self
    {
        return new self(self::IN_PROGRESS, 'Your payment is still being processed. You don\'t need to pay again; we\'ll confirm your order when it clears.');
    }

    /** Pay.com couldn't say what became of the order's earlier session. */
    public static function tryAgain(): self
    {
        return new self('payCom.checkout.tryAgain', 'The payment could not be started. Please try again in a moment.');
    }

    public static function notPayable(): self
    {
        return new self('payCom.checkout.notPayable', 'This order can\'t be paid here.');
    }

    public static function cardGone(): self
    {
        return new self('payCom.checkout.cardGone', 'This saved card can no longer be used. Please choose another card.');
    }

    public function isInProgress(): bool
    {
        return $this->snippet === self::IN_PROGRESS;
    }
}
