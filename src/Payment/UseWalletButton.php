<?php

declare(strict_types=1);

namespace PayCom\Shopware\Payment;

use Shopware\Core\Checkout\Payment\PaymentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Submit order" with a wallet picked: its own button pays (PayComPaymentHandler::validate()). The
 * storefront shows `error.PAY_COM__USE_WALLET_BUTTON` from the plugin's snippets.
 */
final class UseWalletButton extends PaymentException
{
    public const CODE = 'PAY_COM__USE_WALLET_BUTTON';

    public function __construct(string $wallet)
    {
        parent::__construct(Response::HTTP_BAD_REQUEST, self::CODE, \sprintf('Use the %s button to pay.', $wallet), ['%name%' => $wallet]);
    }
}
