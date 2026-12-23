<?php

declare(strict_types=1);

namespace PayCom\Shopware\Subscriber;

use PayCom\Shopware\Order\LinkRepository;
use PayCom\Shopware\Order\PaymentActionFailed;
use PayCom\Shopware\Order\PaymentReview;
use PayCom\Shopware\Order\Payments;
use PayCom\Shopware\Order\PaymentState;
use PayCom\Shopware\Order\SessionBlocker;
use PayCom\Shopware\Order\TransactionStates;
use PayCom\Shopware\Support\Logger;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Checkout\Order\OrderStates;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\StateMachine\Event\StateMachineTransitionEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * An order cancelled in Shopware (by the merchant, a flow or another plugin), or its Pay.com payment
 * cancelled (the shopper chose another method on the "complete payment" page): an unpaid order's
 * session is blocked so nothing can complete on it afterwards; an authorized order's hold is
 * cancelled, and a payment held for review is given back. A payment that went through anyway is refunded by the Finalizer (a late payment).
 * The plugin's own transitions (TransactionStates::OWN) are left alone.
 */
class OrderCancelledSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly LinkRepository $links,
        private readonly SessionBlocker $blocker,
        private readonly Payments $payments,
        private readonly PaymentReview $review,
        private readonly Logger $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [StateMachineTransitionEvent::class => 'onTransition'];
    }

    public function onTransition(StateMachineTransitionEvent $event): void
    {
        $context = $event->getContext();
        if ($context->hasState(TransactionStates::OWN)) {
            return;
        }
        $to = $event->getToPlace()->getTechnicalName();
        if ($event->getEntityName() === OrderDefinition::ENTITY_NAME && $to === OrderStates::STATE_CANCELLED) {
            $this->cancelled($this->links->forOrder($event->getEntityId(), $context), $context);
        } elseif ($event->getEntityName() === OrderTransactionDefinition::ENTITY_NAME && $to === OrderTransactionStates::STATE_CANCELLED) {
            $link = $this->links->forTransaction($event->getEntityId(), $context);
            $this->cancelled($link, $context);
        }
    }

    private function cancelled(?\PayCom\Shopware\Entity\OrderLink\OrderLinkEntity $link, Context $context): void
    {
        if ($link === null || $this->blocker->handled($link->getOrderId())) {
            return;
        }
        $orderId = $link->getOrderId();

        try {
            if ($link->getPaymentState() === PaymentState::PENDING) {
                $renewal = (string) $link->getSessionId() === '' && (int) $link->getRenewalAttempt() > 0;
                $blocked = $renewal ? SessionBlocker::IN_FLIGHT : $this->blocker->block($link, $context);
                // Cancelled whatever Pay.com said: the reconciler checks its session until it is settled.
                $this->links->save($orderId, ['paymentState' => PaymentState::CANCELLED], $context);
                $this->links->addNote($orderId, match ($blocked) {
                    SessionBlocker::BLOCKED, SessionBlocker::MOVED => 'Cancelled: the Pay.com session can no longer be paid.',
                    SessionBlocker::IN_FLIGHT => 'Cancelled while a Pay.com payment was being processed. If it goes through, it is refunded.',
                    SessionBlocker::PROCESSED => 'Cancelled, but a Pay.com payment went through first; it is refunded.',
                    default => 'Cancelled, but Pay.com could not be told yet; the reconciler tries again.',
                }, $context);
            } elseif ($link->getPaymentState() === PaymentState::AUTHORIZED) {
                $this->payments->void($orderId, $context);
            } elseif ($link->getPaymentState() === PaymentState::ON_HOLD) {
                $this->giveBack($orderId, $context);
            } elseif ($link->getPaymentState() === PaymentState::PROCESSING) {
                $this->links->addNote($orderId, \sprintf(
                    'Cancelled while Pay.com payment %s was waiting for its funds. If they arrive, refund it in the Pay.com dashboard.',
                    (string) $link->getPaymentId()
                ), $context);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Pay.com could not settle a cancelled order', ['order_id' => $orderId, 'error' => $e->getMessage()]);
            $this->links->addNote($orderId, 'Cancelled, but Pay.com could not be told yet; the reconciler checks it.', $context);
        }
    }

    /** Nobody will accept the payment of a cancelled order: the same as Deny. */
    private function giveBack(string $orderId, Context $context): void
    {
        try {
            $this->review->deny($orderId, $context);
        } catch (PaymentActionFailed $e) {
            $this->links->addNote($orderId, 'Cancelled, but the payment held for review was not given back: ' . $e->getMessage() . ' Deny it here, or refund it in the Pay.com dashboard.', $context);
        }
    }
}
