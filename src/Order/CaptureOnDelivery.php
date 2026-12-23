<?php

declare(strict_types=1);

namespace PayCom\Shopware\Order;

use PayCom\Shopware\Config\Settings;
use PayCom\Shopware\Support\Logger;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryStates;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\StateMachine\Event\StateMachineTransitionEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * "Capture when the order ships" (authorize only): the delivery's Shipped (or Shipped partially)
 * status captures the order's authorization in full: Pay.com captures a hold once, and it expires
 * after 7 days. A capture that fails (an expired or released authorization, Pay.com unreachable)
 * never undoes the shipment: the order keeps its authorization, gets a note, and the scheduled check
 * (CaptureCheckTask) tries again while the authorization lasts.
 */
class CaptureOnDelivery implements EventSubscriberInterface
{
    /**
     * @param EntityRepository<OrderDeliveryCollection> $deliveryRepository
     */
    public function __construct(
        private readonly EntityRepository $deliveryRepository,
        private readonly LinkRepository $links,
        private readonly Payments $payments,
        private readonly Settings $settings,
        private readonly OrderReader $orders,
        private readonly Logger $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [StateMachineTransitionEvent::class => 'onTransition'];
    }

    public function onTransition(StateMachineTransitionEvent $event): void
    {
        if ($event->getEntityName() !== OrderDeliveryDefinition::ENTITY_NAME
            || !\in_array($event->getToPlace()->getTechnicalName(), [OrderDeliveryStates::STATE_SHIPPED, OrderDeliveryStates::STATE_PARTIALLY_SHIPPED], true)
        ) {
            return;
        }
        $delivery = $this->deliveryRepository->search(new Criteria([$event->getEntityId()]), $event->getContext())->getEntities()->first();
        if ($delivery instanceof OrderDeliveryEntity) {
            $this->capture($delivery->getOrderId(), $event->getContext(), 'shipment');
        }
    }

    /** Capture an authorized order that shipped; true when it holds no authorization any more. */
    public function capture(string $orderId, Context $context, string $trigger): bool
    {
        $link = $this->links->forOrder($orderId, $context);
        $order = $link !== null ? $this->orders->find($orderId, $context) : null;
        if ($link === null || $order === null || $link->getPaymentState() !== PaymentState::AUTHORIZED
            || !$this->settings->captureOnDelivery($order->getSalesChannelId())
        ) {
            return true;
        }
        if ($link->getCaptureUncertainAt() !== null) {
            // Maybe it went through: only a person who looked in the Pay.com dashboard captures it again.
            return false;
        }

        try {
            $result = $this->payments->capture($orderId, $context, $trigger);

            return $result->outcome === 'paid' || $result->outcome === 'already_final';
        } catch (\Throwable $e) {
            $this->logger->warning('Pay.com capture on shipment failed', ['order_id' => $orderId, 'error' => $e->getMessage()]);
            if ($e instanceof PaymentActionFailed && $e->isUncertain()) {
                $this->links->save($orderId, ['captureUncertainAt' => new \DateTimeImmutable()], $context);
                $this->links->addNote($orderId, 'The shipment asked Pay.com to capture the authorization. ' . $e->getMessage(), $context);

                return false;
            }
            $this->links->addNote($orderId, 'The shipment could not capture the Pay.com authorization: ' . $e->getMessage() . ' Capture it from the order.', $context);

            return false;
        }
    }

    /**
     * Authorized orders of the last 8 days whose delivery shipped but whose capture didn't go
     * through (Pay.com was unreachable, or the delivery was marked shipped by an import).
     *
     * @return int how many were captured
     */
    public function retryShipped(Context $context): int
    {
        $captured = 0;
        foreach ($this->links->toCheck([PaymentState::AUTHORIZED], new \DateTimeImmutable('-8 days')) as $id) {
            $link = $this->links->byId($id);
            $order = $link !== null ? $this->orders->find($link->getOrderId(), $context) : null;
            if ($link === null) {
                continue;
            }
            $shipped = false;
            foreach ($order?->getDeliveries() ?? [] as $delivery) {
                $shipped = $shipped || \in_array($delivery->getStateMachineState()?->getTechnicalName(), [OrderDeliveryStates::STATE_SHIPPED, OrderDeliveryStates::STATE_PARTIALLY_SHIPPED], true);
            }
            if ($shipped && $this->capture($link->getOrderId(), $context, 'shipment check')) {
                ++$captured;
            }
        }

        return $captured;
    }
}
