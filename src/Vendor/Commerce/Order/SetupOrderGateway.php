<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Order;

use PayCom\Shopware\Vendor\Commerce\Model\SavedPaymentMethod;
use PayCom\Shopware\Vendor\Commerce\Model\SetupSession;
/**
 * Optional, next to OrderGateway, for platforms that take orders with nothing to pay now that must
 * keep the customer's card for later payments (a subscription's free trial). The customer saves the
 * card on a setup session (OrderSnapshot::$setupSessionId) instead of paying, and
 * Finalizer::finalize() reads that session from the API: once it saved a card for the order's
 * customer, the finalizer calls markSetUp(). Without this interface, finalize() never looks at a
 * setup session.
 */
interface SetupOrderGateway
{
    /**
     * The order costs nothing now and its card is saved: complete it, keep the card for its later
     * payments, and add an order note. Must be safe to repeat.
     */
    public function markSetUp(OrderSnapshot $order, SetupSession $session, SavedPaymentMethod $method): void;
}
