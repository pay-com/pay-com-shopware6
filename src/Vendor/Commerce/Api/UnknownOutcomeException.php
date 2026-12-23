<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Api;

/**
 * Pay.com answered that something went wrong while it moved money, and can't say whether the money
 * moved: its provider may have received the request before the error. Sending it again with another key
 * could move the money twice, so a person must look at the payment in the Pay.com dashboard.
 */
final class UnknownOutcomeException extends TransportException
{
    public static function after(ApiException $error): self
    {
        return new self('Pay.com could not confirm whether this went through. Check the payment in the Pay.com dashboard before trying again.', $error->httpStatus(), $error);
    }
}
