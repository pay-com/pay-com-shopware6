<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Api;

/**
 * Pay.com answered with an error envelope: {"error": {"type", "code", "message"}}.
 */
final class ApiException extends \RuntimeException
{
    /** @var int */
    private $httpStatus;
    /** @var string|null */
    private $errorType;
    /** @var string|null */
    private $errorCode;
    /** @var array<string, mixed> the whole error object */
    private $details;
    /**
     * @param array<string, mixed> $details the error object, for fields beyond type, code and message
     */
    public function __construct(int $httpStatus, ?string $errorType, ?string $errorCode, string $message, array $details = [])
    {
        parent::__construct($message, $httpStatus);
        $this->httpStatus = $httpStatus;
        $this->errorType = $errorType;
        $this->errorCode = $errorCode;
        $this->details = $details;
    }
    /**
     * The charge a declined POST /charges created (error.charge): Pay.com answers a decline with
     * HTTP 400 and the failed charge's id.
     */
    public function chargeId(): ?string
    {
        $charge = $this->details['charge'] ?? null;
        return \is_string($charge) && $charge !== '' ? $charge : null;
    }
    /**
     * The error object's details list, for example the failed domain checks of
     * POST /payment_method_domains/register: [{domain, url, message, status_code}].
     *
     * @return array<int, array<string, mixed>>
     */
    public function details(): array
    {
        $details = $this->details['details'] ?? null;
        return \is_array($details) ? array_values(array_filter($details, '\is_array')) : [];
    }
    /** The issuer's reason for a decline, for example "insufficient_funds". */
    public function declineCode(): ?string
    {
        $code = $this->details['decline_code'] ?? null;
        return \is_string($code) && $code !== '' ? $code : null;
    }
    public function httpStatus(): int
    {
        return $this->httpStatus;
    }
    public function errorType(): ?string
    {
        return $this->errorType;
    }
    public function errorCode(): ?string
    {
        return $this->errorCode;
    }
    /** PATCH on a session is refused while a payment on it is being processed. */
    public function isTransactionInFlight(): bool
    {
        return $this->errorCode === 'transaction_in_flight';
    }
    /** Blocking a session that already produced a payment. */
    public function isSessionAlreadyProcessed(): bool
    {
        return $this->errorCode === 'session_already_processed';
    }
    /** The same idempotency key was reused while the first request is still running, or with a different body. */
    public function isIdempotencyConflict(): bool
    {
        return $this->httpStatus === 409;
    }
    /**
     * The key was used before with another body: an earlier request reached Pay.com, and what became of
     * it is not in this answer.
     */
    public function isIdempotencyMismatch(): bool
    {
        return $this->httpStatus === 400 && $this->errorType === 'idempotency_error';
    }
    public function isRetryable(): bool
    {
        return $this->httpStatus === 409 || $this->httpStatus === 429 || $this->httpStatus >= 500;
    }
    /**
     * Whether the same request may still succeed with the same idempotency key. Pay.com answers a key
     * it already answered with that first answer, for 24 hours: after any other error, a repeat needs
     * a new key (PaymentActions).
     */
    public function isSameKeyRetryable(): bool
    {
        return \in_array($this->httpStatus, [409, 429, 502, 503, 504], \true) && !$this->isSessionAlreadyProcessed();
    }
    /** The API refused the billing or shipping details themselves. */
    public function isAboutContactDetails(): bool
    {
        return $this->httpStatus === 400 && preg_match('/billing_details|shipping/', $this->getMessage()) === 1;
    }
}
