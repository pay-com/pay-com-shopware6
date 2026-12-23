<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Connect;

/**
 * Connecting failed. The message is safe to show to the merchant; the reason is for logs.
 */
final class ConnectException extends \RuntimeException
{
    /** @var string */
    private $reason;
    /** @var int */
    private $httpStatus;
    public function __construct(string $reason, string $message, int $httpStatus = 0)
    {
        parent::__construct($message);
        $this->reason = $reason;
        $this->httpStatus = $httpStatus;
    }
    /** A stable code: access_denied, issuer_mismatch, token_exchange_failed, ... */
    public function reason(): string
    {
        return $this->reason;
    }
    public function httpStatus(): int
    {
        return $this->httpStatus;
    }
    /** Pay.com no longer accepts the key (revoked, or never valid). */
    public function isUnauthorized(): bool
    {
        return $this->httpStatus === 401 || $this->httpStatus === 403;
    }
}
