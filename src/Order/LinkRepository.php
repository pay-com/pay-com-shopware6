<?php

declare(strict_types=1);

namespace PayCom\Shopware\Order;

use PayCom\Shopware\Vendor\Commerce\Support\Redact;
use PayCom\Shopware\Entity\OrderLink\OrderLinkCollection;
use PayCom\Shopware\Entity\OrderLink\OrderLinkEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * pay_com_order_link rows: one per order, found by order, session, reference, return token or charge.
 * They are written in the system scope: an admin user's role needs only the plugin's own privilege,
 * which the route that starts an action checks.
 */
class LinkRepository
{
    /** Notes kept per order, newest last. */
    private const MAX_NOTES = 50;

    /**
     * @param EntityRepository<OrderLinkCollection> $linkRepository
     */
    public function __construct(private readonly EntityRepository $linkRepository)
    {
    }

    public function forOrder(string $orderId, ?Context $context = null): ?OrderLinkEntity
    {
        return $this->first((new Criteria())->addFilter(
            new EqualsFilter('orderId', $orderId),
            new EqualsFilter('orderVersionId', Defaults::LIVE_VERSION),
        ), $context);
    }

    public function byId(string $id): ?OrderLinkEntity
    {
        return $this->first(new Criteria([$id]));
    }

    public function forTransaction(string $transactionId, ?Context $context = null): ?OrderLinkEntity
    {
        return $this->first((new Criteria())->addFilter(new EqualsFilter('orderTransactionId', $transactionId)), $context);
    }

    public function bySessionId(string $sessionId): ?OrderLinkEntity
    {
        return $sessionId === '' ? null : $this->first((new Criteria())->addFilter(new EqualsFilter('sessionId', $sessionId)));
    }

    public function byReference(string $reference): ?OrderLinkEntity
    {
        return $reference === '' ? null : $this->first((new Criteria())->addFilter(new EqualsFilter('reference', $reference)));
    }

    public function byReturnToken(string $token): ?OrderLinkEntity
    {
        return $token === '' ? null : $this->first((new Criteria())->addFilter(new EqualsFilter('returnTokenHash', self::hashToken($token))));
    }

    /** The order a charge belongs to: its payment, its capture or a renewal's charge. */
    public function byCharge(string $chargeId): ?OrderLinkEntity
    {
        if ($chargeId === '') {
            return null;
        }

        return $this->first((new Criteria())->addFilter(new MultiFilter(MultiFilter::CONNECTION_OR, [
            new EqualsFilter('paymentId', $chargeId),
            new EqualsFilter('captureChargeId', $chargeId),
            new EqualsFilter('renewalChargeId', $chargeId),
        ])));
    }

    /**
     * A paid order of the same subscription whose card was saved for later payments.
     */
    public function savedForSubscription(string $subscriptionId): ?OrderLinkEntity
    {
        $criteria = (new Criteria())
            ->addFilter(new EqualsFilter('subscriptionId', $subscriptionId))
            ->addSorting(new FieldSorting('createdAt', FieldSorting::DESCENDING));
        foreach ($this->search($criteria) as $link) {
            if ($link->getSavedPaymentMethod() !== null && $link->getSavedPaymentMethod() !== '') {
                return $link;
            }
        }

        return null;
    }

    /**
     * The orders in the given payment states whose payment was started since $started, or is known to
     * be in progress since $inProgress; the one checked longest ago first.
     *
     * @param list<string> $states
     * @return list<string> link ids, for byId()
     */
    public function toCheck(array $states, \DateTimeInterface $started, ?\DateTimeInterface $inProgress = null, bool $unsettledOnly = false): array
    {
        $since = [new RangeFilter('paymentStartedAt', [RangeFilter::GTE => $started->format(Defaults::STORAGE_DATE_TIME_FORMAT)])];
        if ($inProgress !== null) {
            $since[] = new RangeFilter('inProgressSince', [RangeFilter::GTE => $inProgress->format(Defaults::STORAGE_DATE_TIME_FORMAT)]);
        }
        $criteria = (new Criteria())
            ->addFilter(new EqualsAnyFilter('paymentState', $states))
            ->addFilter(new MultiFilter(MultiFilter::CONNECTION_OR, $since))
            ->addSorting(new FieldSorting('checkedAt', FieldSorting::ASCENDING), new FieldSorting('paymentStartedAt', FieldSorting::ASCENDING));
        if ($unsettledOnly) {
            $criteria->addFilter(new EqualsFilter('closedSettledAt', null));
        }

        // Only the ids: a shop can have thousands of unpaid orders. Each link is read fresh when it is checked.
        return array_values(array_filter($this->linkRepository->searchIds($criteria, Context::createCLIContext())->getIds(), 'is_string'));
    }

    /**
     * A payment on the order's session is being processed (a card right now, or a bank payment that
     * waits days for its funds): kept on the order once, with one note, so the reconciler watches it
     * for longer and nothing asks the shopper to pay again.
     */
    public function seenInProgress(OrderLinkEntity $link, ?Context $context = null): void
    {
        if ($link->getInProgressSince() !== null) {
            return;
        }
        $since = new \DateTimeImmutable();
        $link->setInProgressSince($since);
        $this->save($link->getOrderId(), ['inProgressSince' => $since], $context);
        $this->addNote($link->getOrderId(), 'A Pay.com payment for this order is being processed. A bank payment can take days to clear: don\'t ship yet, the order is updated when it does.', $context);
    }

    /**
     * Create or change an order's link.
     *
     * @param array<string, mixed> $fields
     */
    public function save(string $orderId, array $fields, ?Context $context = null): void
    {
        $existing = $this->forOrder($orderId, $context);
        $data = ['id' => $existing?->getId() ?? Uuid::randomHex(), 'orderId' => $orderId, 'orderVersionId' => Defaults::LIVE_VERSION] + $fields;
        ($context ?? Context::createCLIContext())->scope(Context::SYSTEM_SCOPE, function (Context $context) use ($data): void {
            $this->linkRepository->upsert([$data], $context);
        });
    }

    /** An order note, through Redact::text(): no card numbers, pm_ ids or secrets. */
    public function addNote(string $orderId, string $text, ?Context $context = null): void
    {
        $link = $this->forOrder($orderId, $context);
        $notes = $link?->getNotes() ?? [];
        $notes[] = ['at' => (new \DateTimeImmutable())->format(\DATE_ATOM), 'text' => Redact::text($text)];
        $this->save($orderId, ['notes' => \array_slice($notes, -self::MAX_NOTES)], $context);
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    private function first(Criteria $criteria, ?Context $context = null): ?OrderLinkEntity
    {
        $criteria->setLimit(1);
        $link = $this->linkRepository->search($criteria, $context ?? Context::createCLIContext())->getEntities()->first();

        return $link instanceof OrderLinkEntity ? $link : null;
    }

    /**
     * @return list<OrderLinkEntity>
     */
    private function search(Criteria $criteria): array
    {
        return array_values($this->linkRepository->search($criteria, Context::createCLIContext())->getEntities()->getElements());
    }
}
