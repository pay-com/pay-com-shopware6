<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Model;

/**
 * The fields of a v1 payment session that plugins act on. The raw response stays available
 * in $raw for anything else.
 */
final class PaymentSession
{
    public const STATUS_OPEN = 'open';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';
    /** Only part of the amount was approved, and taken. */
    public const STATUS_COMPLETED_PARTIALLY = 'completed_partially';
    /** Pay.com sent no status: a payment on the session is between two steps. */
    public const STATUS_UNKNOWN = '';
    /** @var string */
    public $id;
    /** @var string */
    public $status;
    /** @var int minor units */
    public $amount;
    /** @var string lower-case ISO 4217 */
    public $currency;
    /** @var bool */
    public $capture;
    /** @var string|null */
    public $reference;
    /** @var array<string, mixed> */
    public $metadata;
    /** @var string|null chrg_… when the session captured */
    public $chargeId;
    /** @var string|null hld_… when the session only authorized */
    public $holdId;
    /** @var string|null only present on create and refresh responses */
    public $clientSecret;
    /** @var string|null pm_… the payment used */
    public $paymentMethodId;
    /** @var string|null */
    public $customerReferenceId;
    /** @var string|null */
    public $failureCode;
    /** @var string|null */
    public $failureReason;
    /** @var array<string, mixed> */
    public $raw;
    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['id', 'amount', 'currency'] as $field) {
            if (!isset($data[$field])) {
                throw new \UnexpectedValueException(sprintf('Payment session response is missing "%s".', $field));
            }
        }
        $session = new self();
        $session->id = (string) $data['id'];
        $session->status = isset($data['status']) ? (string) $data['status'] : self::STATUS_UNKNOWN;
        $session->amount = (int) $data['amount'];
        $session->currency = strtolower((string) $data['currency']);
        $session->capture = !isset($data['capture']) || (bool) $data['capture'];
        $session->reference = isset($data['reference']) ? (string) $data['reference'] : null;
        $session->metadata = isset($data['metadata']) && \is_array($data['metadata']) ? $data['metadata'] : [];
        $session->chargeId = isset($data['charge']) ? (string) $data['charge'] : null;
        $session->holdId = isset($data['hold']) ? (string) $data['hold'] : null;
        $session->clientSecret = isset($data['client_secret']) ? (string) $data['client_secret'] : null;
        $session->paymentMethodId = isset($data['payment_method']) ? (string) $data['payment_method'] : null;
        $session->customerReferenceId = isset($data['customer_reference_id']) ? (string) $data['customer_reference_id'] : null;
        $session->failureCode = isset($data['failure_code']) ? (string) $data['failure_code'] : null;
        // The API sends failure_message; its docs call it failure_reason.
        $session->failureReason = isset($data['failure_message']) ? (string) $data['failure_message'] : (isset($data['failure_reason']) ? (string) $data['failure_reason'] : null);
        $session->raw = $data;
        return $session;
    }
    /**
     * The payment method this session saved for the customer: set only when Pay.com says the
     * method was set up for future payments (payment_method_details.setup_future_usage): the shopper
     * ticked the drop-in's "save card" box, or the session has a setup_future_usage. That one saves
     * every card, ticked or not, so send it only when the shop must save the card (a subscription).
     */
    public function savedPaymentMethod(): ?SavedPaymentMethod
    {
        $details = isset($this->raw['payment_method_details']) && \is_array($this->raw['payment_method_details']) ? $this->raw['payment_method_details'] : [];
        if ($this->paymentMethodId === null || empty($details['setup_future_usage'])) {
            return null;
        }
        return SavedPaymentMethod::fromDetails($this->paymentMethodId, $details);
    }
    /**
     * Nothing was paid on the session and nothing can be: declined, expired, or ended in an error at
     * the provider, which reads "completed" without a charge or hold but with the reason.
     */
    public function hasFailed(): bool
    {
        return $this->status === self::STATUS_FAILED || $this->status === self::STATUS_COMPLETED && $this->paymentId() === null && ($this->failureCode !== null || $this->failureReason !== null);
    }
    /**
     * The session failed without anyone trying to pay on it: it ran out of time.
     */
    public function expiredUnused(): bool
    {
        return $this->status === self::STATUS_FAILED && $this->paymentMethodId === null;
    }
    /** The charge or hold this session produced, if any. */
    public function paymentId(): ?string
    {
        return $this->chargeId ?? $this->holdId;
    }
}
