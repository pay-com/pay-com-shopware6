<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Model;

/**
 * A v1 setup session (ss_…): saves a payment method for a customer without charging it, for
 * example from a shop's "Add payment method" page.
 */
final class SetupSession
{
    public const STATUS_OPEN = 'open';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';
    /** @var string */
    public $id;
    /** @var string */
    public $status;
    /** @var string|null */
    public $customerReferenceId;
    /** @var string|null only present on create */
    public $clientSecret;
    /** @var string|null pm_… once the session completed */
    public $paymentMethodId;
    /** @var array<string, mixed> */
    public $metadata;
    /** @var string|null */
    public $failureReason;
    /** @var array<string, mixed> */
    public $raw;
    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        if (!isset($data['id'])) {
            throw new \UnexpectedValueException('Setup session response is missing "id".');
        }
        $session = new self();
        $session->id = (string) $data['id'];
        $session->status = isset($data['status']) ? (string) $data['status'] : self::STATUS_OPEN;
        $session->customerReferenceId = isset($data['customer_reference_id']) ? (string) $data['customer_reference_id'] : null;
        $session->clientSecret = isset($data['client_secret']) ? (string) $data['client_secret'] : null;
        $session->paymentMethodId = isset($data['payment_method']) ? (string) $data['payment_method'] : null;
        $session->metadata = isset($data['metadata']) && \is_array($data['metadata']) ? $data['metadata'] : [];
        // The API sends failure_message; its docs call it failure_reason.
        $session->failureReason = isset($data['failure_message']) ? (string) $data['failure_message'] : (isset($data['failure_reason']) ? (string) $data['failure_reason'] : null);
        $session->raw = $data;
        return $session;
    }
    /** The payment method the session saved, once it completed. */
    public function savedPaymentMethod(): ?SavedPaymentMethod
    {
        if ($this->status !== self::STATUS_COMPLETED || $this->paymentMethodId === null) {
            return null;
        }
        $details = isset($this->raw['payment_method_details']) && \is_array($this->raw['payment_method_details']) ? $this->raw['payment_method_details'] : [];
        return SavedPaymentMethod::fromDetails($this->paymentMethodId, $details);
    }
}
