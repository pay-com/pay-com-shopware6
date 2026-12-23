<?php

declare(strict_types=1);

namespace PayCom\Shopware\SavedCards;

use PayCom\Shopware\Entity\SavedCard\SavedCardCollection;
use PayCom\Shopware\Entity\SavedCard\SavedCardEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * A customer's saved cards (pay_com_saved_card), of the stack and environment they were saved in:
 * other environments' cards are never listed or paid with.
 */
class SavedCards
{
    /**
     * @param EntityRepository<SavedCardCollection> $cardRepository
     */
    public function __construct(private readonly EntityRepository $cardRepository)
    {
    }

    /**
     * @return list<SavedCardEntity>
     */
    public function forCustomer(string $customerId, string $environment, Context $context): array
    {
        $criteria = (new Criteria())
            ->addFilter(new EqualsFilter('customerId', $customerId), new EqualsFilter('environment', $environment))
            ->addSorting(new FieldSorting('createdAt', FieldSorting::DESCENDING));

        return array_values($this->cardRepository->search($criteria, $context)->getEntities()->getElements());
    }

    /** The card, if it is this customer's and of this environment. */
    public function owned(string $id, string $customerId, string $environment, Context $context): ?SavedCardEntity
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        $card = $this->cardRepository->search(new Criteria([$id]), $context)->getEntities()->first();
        if (!$card instanceof SavedCardEntity || $card->getCustomerId() !== $customerId || $card->getEnvironment() !== $environment) {
            return null;
        }

        return $card;
    }

    /**
     * Keep a card once per customer (the same pm_ again only updates its details).
     *
     * @param array{brand?: ?string, last4?: ?string, exp_month?: ?int, exp_year?: ?int} $details
     */
    public function keep(string $customerId, string $customerReference, string $paymentMethodId, string $environment, array $details, Context $context): void
    {
        $criteria = (new Criteria())->addFilter(new EqualsFilter('customerId', $customerId), new EqualsFilter('paymentMethodId', $paymentMethodId));
        $existing = $this->cardRepository->searchIds($criteria, $context)->firstId();
        $this->cardRepository->upsert([[
            'id' => $existing ?? Uuid::randomHex(),
            'customerId' => $customerId,
            'paymentMethodId' => $paymentMethodId,
            'customerReference' => $customerReference,
            'environment' => $environment,
            'brand' => $details['brand'] ?? null,
            'last4' => $details['last4'] ?? null,
            'expMonth' => $details['exp_month'] ?? null,
            'expYear' => $details['exp_year'] ?? null,
        ]], $context);
    }

    public function delete(string $id, Context $context): void
    {
        $this->cardRepository->delete([['id' => $id]], $context);
    }
}
