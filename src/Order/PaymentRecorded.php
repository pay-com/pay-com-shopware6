<?php

declare(strict_types=1);

namespace PayCom\Shopware\Order;

use PayCom\Shopware\Vendor\Commerce\Model\PaymentSession;

/**
 * Dispatched once the Finalizer has recorded a payment on an order (paid, authorized or funds
 * pending), inside the finalize lock. Saved cards keep the card the session saved.
 */
class PaymentRecorded
{
    public function __construct(
        public readonly string $orderId,
        public readonly string $state,
        public readonly ?PaymentSession $session,
        public readonly ?string $customerId,
        public readonly ?string $customerReference,
        public readonly ?string $environment,
    ) {
    }
}
