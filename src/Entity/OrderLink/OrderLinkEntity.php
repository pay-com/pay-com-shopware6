<?php

declare(strict_types=1);

namespace PayCom\Shopware\Entity\OrderLink;

use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;

class OrderLinkEntity extends Entity
{
    use EntityIdTrait;

    /**
     * What an order's link starts with when the order gets a new payment (another session, the next
     * try of a renewal). The payments given back, the notes and the attempts stay.
     */
    public const NO_PAYMENT = [
        'paymentId' => null,
        'captureChargeId' => null,
        'renewalChargeId' => null,
        'chargedAmount' => null,
        'acceptedAmount' => null,
        'acceptedCurrency' => null,
        'refunds' => null,
        'reviewReason' => null,
        'reviewPaymentId' => null,
        'inProgressSince' => null,
        'captureUncertainAt' => null,
        'closedSettledAt' => null,
        'checkedAt' => null,
    ];

    protected string $orderId;

    protected ?string $orderVersionId = null;

    protected ?string $orderTransactionId = null;

    protected ?string $salesChannelId = null;

    protected ?string $sessionId = null;

    protected ?string $reference = null;

    protected ?string $environment = null;

    protected ?string $returnTokenHash = null;

    protected ?string $customerReference = null;

    protected ?string $saveMode = null;

    protected ?string $paymentState = null;

    protected ?string $paymentId = null;

    protected ?string $captureChargeId = null;

    protected ?string $renewalChargeId = null;

    protected ?int $renewalAttempt = null;

    protected ?string $savedPaymentMethod = null;

    protected ?string $subscriptionId = null;

    /** @var list<string>|null */
    protected ?array $voidedPaymentIds = null;

    /** @var list<array{id: string, amount: int, source: string, at: string, status?: string, shopwareRefundId?: string}>|null */
    protected ?array $refunds = null;

    /** @var list<array{at: string, text: string}>|null */
    protected ?array $notes = null;

    protected ?string $reviewReason = null;

    protected ?string $reviewPaymentId = null;

    protected ?int $chargedAmount = null;

    protected ?int $acceptedAmount = null;

    protected ?string $acceptedCurrency = null;

    protected ?\DateTimeInterface $paymentStartedAt = null;

    protected ?\DateTimeInterface $inProgressSince = null;

    protected ?\DateTimeInterface $captureUncertainAt = null;

    protected ?\DateTimeInterface $checkedAt = null;

    protected ?\DateTimeInterface $closedSettledAt = null;

    protected ?OrderEntity $order = null;

    public function getOrderId(): string
    {
        return $this->orderId;
    }

    public function getOrderVersionId(): ?string
    {
        return $this->orderVersionId;
    }

    public function getOrder(): ?OrderEntity
    {
        return $this->order;
    }

    public function setOrder(?OrderEntity $order): void
    {
        $this->order = $order;
    }

    public function getOrderTransactionId(): ?string
    {
        return $this->orderTransactionId;
    }

    public function getSalesChannelId(): ?string
    {
        return $this->salesChannelId;
    }

    public function getSessionId(): ?string
    {
        return $this->sessionId;
    }

    public function getReference(): ?string
    {
        return $this->reference;
    }

    /** "<stack>:<environment>", for example "production:sandbox". */
    public function getEnvironment(): ?string
    {
        return $this->environment;
    }

    public function getReturnTokenHash(): ?string
    {
        return $this->returnTokenHash;
    }

    public function getCustomerReference(): ?string
    {
        return $this->customerReference;
    }

    public function getSaveMode(): ?string
    {
        return $this->saveMode;
    }

    public function getPaymentState(): ?string
    {
        return $this->paymentState;
    }

    public function getPaymentId(): ?string
    {
        return $this->paymentId;
    }

    public function getCaptureChargeId(): ?string
    {
        return $this->captureChargeId;
    }

    /** A charge the shop created server to server for this order (a subscription renewal). */
    public function getRenewalChargeId(): ?string
    {
        return $this->renewalChargeId;
    }

    /** Which try of the renewal charge the last one was; each has its own idempotency key. */
    public function getRenewalAttempt(): ?int
    {
        return $this->renewalAttempt;
    }

    public function getSavedPaymentMethod(): ?string
    {
        return $this->savedPaymentMethod;
    }

    public function getSubscriptionId(): ?string
    {
        return $this->subscriptionId;
    }

    /** @return list<string> */
    public function getVoidedPaymentIds(): array
    {
        return array_values(array_filter($this->voidedPaymentIds ?? [], 'is_string'));
    }

    /** @return list<array{id: string, amount: int, source: string, at: string, status?: string, shopwareRefundId?: string}> */
    public function getRefunds(): array
    {
        return array_values($this->refunds ?? []);
    }

    /** What went back to the shopper, or is on its way: a refund the bank refused doesn't count. */
    public function refundedAmount(): int
    {
        return array_sum(array_map(
            static fn (array $refund): int => ($refund['status'] ?? '') === 'failed' ? 0 : (int) $refund['amount'],
            $this->getRefunds()
        ));
    }

    /** @return list<array{at: string, text: string}> */
    public function getNotes(): array
    {
        return array_values($this->notes ?? []);
    }

    public function getReviewReason(): ?string
    {
        return $this->reviewReason;
    }

    /** The payment a person must accept or deny (OrderSnapshot::$reviewPaymentId). */
    public function getReviewPaymentId(): ?string
    {
        return $this->reviewPaymentId;
    }

    /** What the recorded payment charged, in minor units: the order's total can be edited afterwards. */
    public function getChargedAmount(): ?int
    {
        return $this->chargedAmount;
    }

    public function getAcceptedAmount(): ?int
    {
        return $this->acceptedAmount;
    }

    public function getAcceptedCurrency(): ?string
    {
        return $this->acceptedCurrency;
    }

    /** When the order's session was made, or its renewal charge first sent. */
    public function getPaymentStartedAt(): ?\DateTimeInterface
    {
        return $this->paymentStartedAt;
    }

    /** When a payment was seen being processed on the order's session (a bank payment waits for days). */
    public function getInProgressSince(): ?\DateTimeInterface
    {
        return $this->inProgressSince;
    }

    /** Since when nobody knows whether the shipment's capture went through. */
    public function getCaptureUncertainAt(): ?\DateTimeInterface
    {
        return $this->captureUncertainAt;
    }

    public function getCheckedAt(): ?\DateTimeInterface
    {
        return $this->checkedAt;
    }

    public function getClosedSettledAt(): ?\DateTimeInterface
    {
        return $this->closedSettledAt;
    }

    public function setOrderId(string $orderId): void
    {
        $this->orderId = $orderId;
    }

    public function setOrderVersionId(?string $orderVersionId): void
    {
        $this->orderVersionId = $orderVersionId;
    }

    public function setOrderTransactionId(?string $orderTransactionId): void
    {
        $this->orderTransactionId = $orderTransactionId;
    }

    public function setSalesChannelId(?string $salesChannelId): void
    {
        $this->salesChannelId = $salesChannelId;
    }

    public function setSessionId(?string $sessionId): void
    {
        $this->sessionId = $sessionId;
    }

    public function setReference(?string $reference): void
    {
        $this->reference = $reference;
    }

    public function setEnvironment(?string $environment): void
    {
        $this->environment = $environment;
    }

    public function setReturnTokenHash(?string $returnTokenHash): void
    {
        $this->returnTokenHash = $returnTokenHash;
    }

    public function setCustomerReference(?string $customerReference): void
    {
        $this->customerReference = $customerReference;
    }

    public function setSaveMode(?string $saveMode): void
    {
        $this->saveMode = $saveMode;
    }

    public function setPaymentState(?string $paymentState): void
    {
        $this->paymentState = $paymentState;
    }

    public function setPaymentId(?string $paymentId): void
    {
        $this->paymentId = $paymentId;
    }

    public function setCaptureChargeId(?string $captureChargeId): void
    {
        $this->captureChargeId = $captureChargeId;
    }

    public function setRenewalChargeId(?string $renewalChargeId): void
    {
        $this->renewalChargeId = $renewalChargeId;
    }

    public function setRenewalAttempt(?int $renewalAttempt): void
    {
        $this->renewalAttempt = $renewalAttempt;
    }

    public function setSavedPaymentMethod(?string $savedPaymentMethod): void
    {
        $this->savedPaymentMethod = $savedPaymentMethod;
    }

    public function setSubscriptionId(?string $subscriptionId): void
    {
        $this->subscriptionId = $subscriptionId;
    }

    /** @param list<string>|null $voidedPaymentIds */
    public function setVoidedPaymentIds(?array $voidedPaymentIds): void
    {
        $this->voidedPaymentIds = $voidedPaymentIds;
    }

    /** @param list<array{id: string, amount: int, source: string, at: string, status?: string, shopwareRefundId?: string}>|null $refunds */
    public function setRefunds(?array $refunds): void
    {
        $this->refunds = $refunds;
    }

    /** @param list<array{at: string, text: string}>|null $notes */
    public function setNotes(?array $notes): void
    {
        $this->notes = $notes;
    }

    public function setReviewReason(?string $reviewReason): void
    {
        $this->reviewReason = $reviewReason;
    }

    public function setReviewPaymentId(?string $reviewPaymentId): void
    {
        $this->reviewPaymentId = $reviewPaymentId;
    }

    public function setChargedAmount(?int $chargedAmount): void
    {
        $this->chargedAmount = $chargedAmount;
    }

    public function setAcceptedAmount(?int $acceptedAmount): void
    {
        $this->acceptedAmount = $acceptedAmount;
    }

    public function setAcceptedCurrency(?string $acceptedCurrency): void
    {
        $this->acceptedCurrency = $acceptedCurrency;
    }

    public function setPaymentStartedAt(?\DateTimeInterface $paymentStartedAt): void
    {
        $this->paymentStartedAt = $paymentStartedAt;
    }

    public function setInProgressSince(?\DateTimeInterface $inProgressSince): void
    {
        $this->inProgressSince = $inProgressSince;
    }

    public function setCaptureUncertainAt(?\DateTimeInterface $captureUncertainAt): void
    {
        $this->captureUncertainAt = $captureUncertainAt;
    }

    public function setCheckedAt(?\DateTimeInterface $checkedAt): void
    {
        $this->checkedAt = $checkedAt;
    }

    public function setClosedSettledAt(?\DateTimeInterface $closedSettledAt): void
    {
        $this->closedSettledAt = $closedSettledAt;
    }
}
