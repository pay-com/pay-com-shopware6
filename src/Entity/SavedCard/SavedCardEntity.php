<?php

declare(strict_types=1);

namespace PayCom\Shopware\Entity\SavedCard;

use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;

class SavedCardEntity extends Entity
{
    use EntityIdTrait;

    protected string $customerId;

    protected string $paymentMethodId;

    protected string $customerReference;

    protected string $environment;

    protected ?string $brand = null;

    protected ?string $last4 = null;

    protected ?int $expMonth = null;

    protected ?int $expYear = null;

    protected ?CustomerEntity $customer = null;

    public function getCustomerId(): string
    {
        return $this->customerId;
    }

    /** The pm_ id. Never in a URL, a log or the page; only in the JSON body that pays it. */
    public function getPaymentMethodId(): string
    {
        return $this->paymentMethodId;
    }

    public function getCustomerReference(): string
    {
        return $this->customerReference;
    }

    public function getEnvironment(): string
    {
        return $this->environment;
    }

    public function getBrand(): ?string
    {
        return $this->brand;
    }

    public function getLast4(): ?string
    {
        return $this->last4;
    }

    public function getExpMonth(): ?int
    {
        return $this->expMonth;
    }

    public function getExpYear(): ?int
    {
        return $this->expYear;
    }

    public function getCustomer(): ?CustomerEntity
    {
        return $this->customer;
    }

    public function setCustomer(?CustomerEntity $customer): void
    {
        $this->customer = $customer;
    }

    /**
     * What the shopper sees: brand, last four digits and expiry. Never the pm_ id.
     *
     * @return array{id: string, brand: string, last4: string, expMonth: ?int, expYear: ?int}
     */
    public function toPublic(): array
    {
        return [
            'id' => $this->getId(),
            'brand' => $this->brand ?? 'card',
            'last4' => $this->last4 ?? '',
            'expMonth' => $this->expMonth,
            'expYear' => $this->expYear,
        ];
    }

    public function setCustomerId(string $customerId): void
    {
        $this->customerId = $customerId;
    }

    public function setPaymentMethodId(string $paymentMethodId): void
    {
        $this->paymentMethodId = $paymentMethodId;
    }

    public function setCustomerReference(string $customerReference): void
    {
        $this->customerReference = $customerReference;
    }

    public function setEnvironment(string $environment): void
    {
        $this->environment = $environment;
    }

    public function setBrand(?string $brand): void
    {
        $this->brand = $brand;
    }

    public function setLast4(?string $last4): void
    {
        $this->last4 = $last4;
    }

    public function setExpMonth(?int $expMonth): void
    {
        $this->expMonth = $expMonth;
    }

    public function setExpYear(?int $expYear): void
    {
        $this->expYear = $expYear;
    }
}
