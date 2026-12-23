<?php

declare(strict_types=1);

namespace PayCom\Shopware\Checkout;

use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Every session's customer_reference_id: a random id per customer, kept in the customer's custom field
 * pay_com_customer_reference ("sw-cust-<uuid>"), never the email or the customer id (two shops on one
 * Pay.com account both have a customer 1). Saved cards are scoped to it. A guest checkout's customer
 * gets one too; only customers with an account save cards.
 */
class CustomerReference
{
    public const FIELD = 'pay_com_customer_reference';

    /**
     * @param EntityRepository<CustomerCollection> $customerRepository
     */
    public function __construct(private readonly EntityRepository $customerRepository)
    {
    }

    public function forCustomer(CustomerEntity $customer, Context $context): string
    {
        $existing = $customer->getCustomFields()[self::FIELD] ?? null;
        if (\is_string($existing) && str_starts_with($existing, 'sw-cust-')) {
            return $existing;
        }
        $reference = 'sw-cust-' . Uuid::randomHex();
        $this->customerRepository->update([['id' => $customer->getId(), 'customFields' => [self::FIELD => $reference]]], $context);
        $customer->setCustomFields(array_merge($customer->getCustomFields() ?? [], [self::FIELD => $reference]));

        return $reference;
    }

    /** A customer's reference, without making one. */
    public function existing(string $customerId, Context $context): ?string
    {
        $customer = $this->customerRepository->search(new \Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria([$customerId]), $context)->getEntities()->first();
        $existing = $customer instanceof CustomerEntity ? ($customer->getCustomFields()[self::FIELD] ?? null) : null;

        return \is_string($existing) && $existing !== '' ? $existing : null;
    }
}
