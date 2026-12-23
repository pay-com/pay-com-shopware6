<?php

declare(strict_types=1);

namespace PayCom\Shopware\Order;

use PayCom\Shopware\Vendor\Commerce\Api\ApiException;
use PayCom\Shopware\Vendor\Commerce\Api\Client;
use PayCom\Shopware\Vendor\Commerce\Finalizer\Finalizer;
use PayCom\Shopware\Vendor\Commerce\Finalizer\FinalizeResult;
use PayCom\Shopware\Vendor\Commerce\Finalizer\Outcome;
use PayCom\Shopware\Vendor\Commerce\Model\PaymentSession;
use PayCom\Shopware\Vendor\Commerce\Support\Lock;
use PayCom\Shopware\Api\ClientFactory;
use PayCom\Shopware\Config\Deployment;
use PayCom\Shopware\Entity\OrderLink\OrderLinkEntity;
use PayCom\Shopware\Support\Logger;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * The one way an order's payment is decided: commerce-core's Finalizer on this order, with the key of the
 * environment the order was paid in, under the per-order database lock. The return URL, the webhook
 * worker, the reconciler and the admin's actions all come here.
 */
class Settlement
{
    /** The order's session can still be paid. */
    public const SESSION_OPEN = 'open';
    /** A payment on it is being processed: a bank payment waits days for its funds. */
    public const SESSION_IN_PROGRESS = 'in_progress';
    /** It ended, was blocked, or Pay.com doesn't know it (any more). */
    public const SESSION_CLOSED = 'closed';

    public function __construct(
        private readonly ClientFactory $clients,
        private readonly OrderReader $orders,
        private readonly LinkRepository $links,
        private readonly TransactionStates $states,
        private readonly EventDispatcherInterface $events,
        private readonly Lock $lock,
        private readonly Logger $logger,
        private readonly Deployment $deployment,
    ) {
    }

    /**
     * @param string $trigger return_url, webhook, reconciler, attach, admin, … for logs and notes.
     * @param string|null $sessionId the session an event is about, which can be one the order had before
     */
    public function settle(string $orderId, string $trigger, ?Context $context = null, ?string $sessionId = null): FinalizeResult
    {
        $context ??= Context::createCLIContext();
        $link = $this->links->forOrder($orderId, $context);
        $order = $this->orders->find($orderId, $context);
        if ($link === null || $order === null) {
            return new FinalizeResult(Outcome::NO_SESSION, 'The order has no Pay.com payment session.');
        }
        $client = $this->clientFor($link);
        if ($client === null) {
            return new FinalizeResult(Outcome::NO_SESSION, 'The order was paid with a key this shop no longer has.');
        }

        try {
            return $this->finalizer($client, $context)->finalize(OrderGateway::snapshot($order, $link), $trigger, $sessionId);
        } catch (ApiException $e) {
            if ($e->httpStatus() !== 404) {
                throw $e;
            }
            $this->logger->warning('Pay.com does not know the order\'s payment', ['order_id' => $orderId, 'environment' => $link->getEnvironment(), 'trigger' => $trigger]);

            return new FinalizeResult(Outcome::NO_SESSION, 'Pay.com does not know the order\'s payment session.');
        }
    }

    /**
     * What the order's session can still do. A payment being processed is kept on the order (one note),
     * for the reconciler and the admin.
     *
     * @return string one of SESSION_*
     */
    public function sessionProgress(OrderLinkEntity $link, ?Context $context = null): string
    {
        $client = $this->clientFor($link);
        if ($client === null || (string) $link->getSessionId() === '') {
            return self::SESSION_CLOSED;
        }

        try {
            $session = $client->getPaymentSession((string) $link->getSessionId());
        } catch (ApiException $e) {
            if ($e->httpStatus() === 404) {
                return self::SESSION_CLOSED;
            }

            throw $e;
        }
        if ($session->status !== PaymentSession::STATUS_OPEN) {
            return self::SESSION_CLOSED;
        }
        if ($client->isPaymentInProgress($session)) {
            $this->links->seenInProgress($link, $context);

            return self::SESSION_IN_PROGRESS;
        }
        if ($link->getInProgressSince() !== null) {
            // A card that was declined: the shopper can try again.
            $link->setInProgressSince(null);
            $this->links->save($link->getOrderId(), ['inProgressSince' => null], $context);
        }

        return self::SESSION_OPEN;
    }

    /** An order that costs nothing (a voucher covers it) is paid as it is: there is no payment to make. */
    public function settleFree(OrderEntity $order, Context $context): void
    {
        $transaction = OrderReader::payComTransaction($order);
        if ($transaction !== null) {
            $this->states->moveTo($transaction->getId(), OrderTransactionStates::STATE_PAID, $context, true, (string) $transaction->getStateMachineState()?->getTechnicalName());
        }
        if ($this->links->forOrder($order->getId(), $context) !== null) {
            $this->links->save($order->getId(), ['paymentState' => PaymentState::PAID, 'chargedAmount' => 0], $context);
            $this->links->addNote($order->getId(), 'The order costs nothing: paid without a Pay.com payment.', $context);
        }
    }

    public function finalizer(Client $client, Context $context): Finalizer
    {
        return new Finalizer($client, $this->gateway($context), $this->lock, $this->logger);
    }

    public function gateway(Context $context): OrderGateway
    {
        return new OrderGateway($this->orders, $this->links, $this->states, $this->events, $context);
    }

    /** The key of the stack and environment the order's session was made in, or null when it's gone. */
    public function clientFor(OrderLinkEntity $link): ?Client
    {
        [$stack, $environment] = array_pad(explode(':', (string) $link->getEnvironment(), 2), 2, '');
        if ($stack !== $this->deployment->stack()->name() || $environment === '') {
            $this->logger->warning('Pay.com order was paid on another stack', ['order_id' => $link->getOrderId()]);

            return null;
        }

        try {
            return $this->clients->forEnvironment($environment, $link->getSalesChannelId());
        } catch (\RuntimeException) {
            $this->logger->warning('Pay.com order has no key for its environment', ['order_id' => $link->getOrderId(), 'environment' => $environment]);

            return null;
        }
    }

    public static function holdsPayment(FinalizeResult $result): bool
    {
        return $result->isSuccessful() || $result->outcome === Outcome::NEEDS_REVIEW;
    }
}
