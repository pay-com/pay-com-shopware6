<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Finalizer;

final class FinalizeResult
{
    /** @var string one of Outcome::* */
    public $outcome;
    /** @var string */
    public $message;
    /** @var string|null */
    public $paymentId;
    public function __construct(string $outcome, string $message, ?string $paymentId = null)
    {
        $this->outcome = $outcome;
        $this->message = $message;
        $this->paymentId = $paymentId;
    }
    /** The shopper can be sent to the thank-you page. */
    public function isSuccessful(): bool
    {
        return \in_array($this->outcome, [Outcome::PAID, Outcome::PROCESSING, Outcome::AUTHORIZED, Outcome::ALREADY_FINAL], \true);
    }
}
