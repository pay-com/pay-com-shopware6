<?php

declare(strict_types=1);

namespace PayCom\Shopware\Order;

use PayCom\Shopware\Vendor\Commerce\Api\ApiException;
use PayCom\Shopware\Vendor\Commerce\Api\TransportException;
use PayCom\Shopware\Vendor\Commerce\Api\UnknownOutcomeException;

/** A capture, void, refund, accept or deny that can't be done; the message can be shown in the admin. */
class PaymentActionFailed extends \RuntimeException
{
    /** The answer was lost, or Pay.com asks to try later: the same action can be repeated safely. */
    public const NO_ANSWER = 'Pay.com didn\'t answer; try again.';

    /** Nobody knows yet whether the money moved: it is neither done nor failed. */
    public function isUnanswered(): bool
    {
        $why = $this->getPrevious();

        return $why instanceof TransportException || ($why instanceof ApiException && $why->isSameKeyRetryable());
    }

    /** Only the Pay.com dashboard can tell whether the money moved: never send it again without a person. */
    public function isUncertain(): bool
    {
        return $this->getPrevious() instanceof UnknownOutcomeException;
    }
}
