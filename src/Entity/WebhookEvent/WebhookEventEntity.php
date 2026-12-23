<?php

declare(strict_types=1);

namespace PayCom\Shopware\Entity\WebhookEvent;

use PayCom\Shopware\Vendor\Commerce\Webhook\Event;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;

class WebhookEventEntity extends Entity
{
    use EntityIdTrait;

    public const QUEUED = 'queued';
    public const DONE = 'done';
    public const DROPPED = 'dropped';

    protected string $eventId;

    protected string $type;

    protected ?string $salesChannelId = null;

    protected ?string $environment = null;

    protected ?string $sessionId = null;

    protected ?string $chargeId = null;

    protected ?string $refundId = null;

    protected ?string $reference = null;

    protected ?string $orderRef = null;

    protected string $status;

    protected int $attempts = 0;

    protected ?\DateTimeInterface $processAfter = null;

    public function getEventId(): string
    {
        return $this->eventId;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getSalesChannelId(): ?string
    {
        return $this->salesChannelId;
    }

    public function getEnvironment(): ?string
    {
        return $this->environment;
    }

    public function getSessionId(): ?string
    {
        return $this->sessionId;
    }

    public function getChargeId(): ?string
    {
        return $this->chargeId;
    }

    public function getRefundId(): ?string
    {
        return $this->refundId;
    }

    public function getReference(): ?string
    {
        return $this->reference;
    }

    public function getOrderRef(): ?string
    {
        return $this->orderRef;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getAttempts(): int
    {
        return $this->attempts;
    }

    public function getProcessAfter(): ?\DateTimeInterface
    {
        return $this->processAfter;
    }

    public function isFailure(): bool
    {
        return \in_array($this->type, ['payment_session.failed', 'charge.failed', 'hold.failed', 'hold.canceled'], true);
    }

    public function isPayment(): bool
    {
        return \in_array($this->type, Event::ORDER_PAYMENT_TYPES, true) && !$this->isFailure();
    }

    public function isRefund(): bool
    {
        return \in_array($this->type, Event::REFUND_TYPES, true);
    }

    public function setEventId(string $eventId): void
    {
        $this->eventId = $eventId;
    }

    public function setType(string $type): void
    {
        $this->type = $type;
    }

    public function setSalesChannelId(?string $salesChannelId): void
    {
        $this->salesChannelId = $salesChannelId;
    }

    public function setEnvironment(?string $environment): void
    {
        $this->environment = $environment;
    }

    public function setSessionId(?string $sessionId): void
    {
        $this->sessionId = $sessionId;
    }

    public function setChargeId(?string $chargeId): void
    {
        $this->chargeId = $chargeId;
    }

    public function setRefundId(?string $refundId): void
    {
        $this->refundId = $refundId;
    }

    public function setReference(?string $reference): void
    {
        $this->reference = $reference;
    }

    public function setOrderRef(?string $orderRef): void
    {
        $this->orderRef = $orderRef;
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
    }

    public function setAttempts(int $attempts): void
    {
        $this->attempts = $attempts;
    }

    public function setProcessAfter(?\DateTimeInterface $processAfter): void
    {
        $this->processAfter = $processAfter;
    }
}
