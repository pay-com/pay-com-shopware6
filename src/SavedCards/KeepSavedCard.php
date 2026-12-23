<?php

declare(strict_types=1);

namespace PayCom\Shopware\SavedCards;

use PayCom\Shopware\Vendor\Commerce\Model\SavedPaymentMethod;
use PayCom\Shopware\Order\LinkRepository;
use PayCom\Shopware\Order\PaymentRecorded;
use PayCom\Shopware\Support\Logger;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Keeps the card a payment saved: only from the session the API returned, only when Pay.com says
 * the method was set up for future payments, only for a customer with an account whose reference the
 * session was made for. Wallet cards (Apple Pay, Google Pay) aren't kept. A session that saved its card
 * for a subscription keeps it on the order's link too, for the renewals.
 */
class KeepSavedCard implements EventSubscriberInterface
{
    /**
     * @param EntityRepository<CustomerCollection> $customerRepository
     */
    public function __construct(
        private readonly SavedCards $cards,
        private readonly LinkRepository $links,
        private readonly EntityRepository $customerRepository,
        private readonly Logger $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [PaymentRecorded::class => 'onPayment'];
    }

    public function onPayment(PaymentRecorded $event): void
    {
        $method = $event->session?->savedPaymentMethod();
        if ($method === null || $event->customerId === null || $event->customerReference === null || $event->environment === null) {
            return;
        }
        if ($event->session?->customerReferenceId === null || !hash_equals($event->customerReference, $event->session->customerReferenceId)) {
            return;
        }
        $context = Context::createCLIContext();
        $link = $this->links->forOrder($event->orderId, $context);
        if ($link !== null && $link->getSubscriptionId() !== null) {
            $this->links->save($event->orderId, ['savedPaymentMethod' => $method->id], $context);
        }
        $customer = $this->customerRepository->search(new Criteria([$event->customerId]), $context)->getEntities()->first();
        if (!$customer instanceof CustomerEntity || $customer->getGuest() || $method->isWallet() || !$method->isCard()) {
            return;
        }
        $this->keep($customer->getId(), $event->customerReference, $method, $event->environment, $context);
    }

    public function keep(string $customerId, string $reference, SavedPaymentMethod $method, string $environment, Context $context): void
    {
        $this->cards->keep($customerId, $reference, $method->id, $environment, [
            'brand' => $method->brand !== '' ? $method->brand : null,
            'last4' => $method->last4 !== '' ? $method->last4 : null,
            'exp_month' => ctype_digit((string) $method->expMonth) ? (int) $method->expMonth : null,
            'exp_year' => ctype_digit((string) $method->expYear) ? (int) $method->expYear : null,
        ], $context);
        $this->logger->info('Pay.com card saved for a customer', ['customer_id' => $customerId]);
    }
}
