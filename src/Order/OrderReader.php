<?php

declare(strict_types=1);

namespace PayCom\Shopware\Order;

use PayCom\Shopware\Vendor\Commerce\Support\Money;
use PayCom\Shopware\Payment\PayComPaymentHandler;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;

/**
 * Reads an order fresh with what the plugin needs: its transactions and their states, currency,
 * customer, addresses and deliveries.
 */
class OrderReader
{
    /**
     * @param EntityRepository<OrderCollection> $orderRepository
     */
    public function __construct(private readonly EntityRepository $orderRepository)
    {
    }

    public function find(string $orderId, ?Context $context = null): ?OrderEntity
    {
        $criteria = new Criteria([$orderId]);
        $criteria->addAssociation('transactions.stateMachineState');
        $criteria->addAssociation('transactions.paymentMethod');
        $criteria->addAssociation('stateMachineState');
        $criteria->addAssociation('currency');
        $criteria->addAssociation('orderCustomer');
        $criteria->addAssociation('billingAddress.country');
        $criteria->addAssociation('billingAddress.countryState');
        $criteria->addAssociation('deliveries.shippingOrderAddress.country');
        $criteria->addAssociation('deliveries.shippingOrderAddress.countryState');
        $criteria->addAssociation('deliveries.stateMachineState');
        $criteria->addAssociation('lineItems');
        $order = $this->orderRepository->search($criteria, $context ?? Context::createCLIContext())->getEntities()->first();

        return $order instanceof OrderEntity ? $order : null;
    }

    /** The order's newest transaction: the one Shopware pays with now. */
    public static function transaction(OrderEntity $order): ?OrderTransactionEntity
    {
        $latest = null;
        foreach ($order->getTransactions() ?? [] as $transaction) {
            if ($latest === null || self::createdAt($transaction) >= self::createdAt($latest)) {
                $latest = $transaction;
            }
        }

        return $latest;
    }

    /** The newest transaction, when it is Pay.com's. */
    public static function payComTransaction(OrderEntity $order): ?OrderTransactionEntity
    {
        $transaction = self::transaction($order);

        return $transaction !== null && self::isPayCom($transaction) ? $transaction : null;
    }

    public static function isPayCom(OrderTransactionEntity $transaction): bool
    {
        return $transaction->getPaymentMethod()?->getHandlerIdentifier() === PayComPaymentHandler::IDENTIFIER;
    }

    public static function currency(OrderEntity $order): string
    {
        return strtolower((string) $order->getCurrency()?->getIsoCode());
    }

    /** The order total in the currency's own minor units. */
    public static function amount(OrderEntity $order): int
    {
        return Money::roundToMinorUnits(\sprintf('%.6F', max(0.0, $order->getAmountTotal())), self::currency($order));
    }

    private static function createdAt(OrderTransactionEntity $transaction): float
    {
        $created = $transaction->getCreatedAt();

        return $created !== null ? (float) $created->format('U.u') : 0.0;
    }
}
