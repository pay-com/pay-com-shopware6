<?php

declare(strict_types=1);

namespace PayCom\Shopware\Webhook;

use PayCom\Shopware\Vendor\Commerce\Finalizer\FinalizeResult;
use PayCom\Shopware\Vendor\Commerce\Finalizer\Outcome;
use PayCom\Shopware\Vendor\Commerce\Webhook\Event;
use PayCom\Shopware\Entity\OrderLink\OrderLinkEntity;
use PayCom\Shopware\Order\LinkRepository;
use PayCom\Shopware\Order\RefundSync;
use PayCom\Shopware\Order\Renewals;
use PayCom\Shopware\Order\Settlement;
use PayCom\Shopware\Support\Logger;
use Shopware\Core\Framework\Context;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * A stored event, once: find its order (session id, then reference, then metadata.order_id; refunds
 * by charge first), then finalize from the API. The webhook is a trigger to re-read, never a source of
 * amounts. An event before its order exists, or whose processing failed, is tried again after 1, 5,
 * 15, 30, 60 and 120 minutes, then dropped (loudly for a completed payment).
 */
#[AsMessageHandler]
class ProcessWebhookEventHandler
{
    public function __construct(
        private readonly EventQueue $queue,
        private readonly LinkRepository $links,
        private readonly Settlement $settlement,
        private readonly RefundSync $refunds,
        private readonly Renewals $renewals,
        private readonly MessageBusInterface $bus,
        private readonly Logger $logger,
    ) {
    }

    public function __invoke(ProcessWebhookEvent $message): void
    {
        $event = $this->queue->get($message->eventRowId);
        if ($event === null || $event['status'] !== 'queued') {
            return;
        }
        $wait = strtotime($event['process_after'] . ' UTC') - time();
        if ($wait > 0) {
            // A redelivery arrived early: this one waits its turn.
            $this->bus->dispatch($message, [new DelayStamp($wait * 1000)]);

            return;
        }
        $refund = \in_array($event['type'], Event::REFUND_TYPES, true);
        $link = $this->find($event, $refund);
        $context = ['event_id' => $event['event_id'], 'type' => $event['type']];
        if ($link === null) {
            $this->retry($message, $event, $context, 'Pay.com webhook for an order not found yet');

            return;
        }

        try {
            if ($refund) {
                $this->refund($link, $event);
            }
            $result = $this->settle($link, $event);
        } catch (\Throwable $e) {
            $this->retry($message, $event, $context + ['order_id' => $link->getOrderId(), 'error' => $e->getMessage()], 'Pay.com webhook processing failed');

            return;
        }
        $this->queue->done($event['id'], $event['attempts']);
        $this->logger->info('Pay.com webhook processed', $context + ['order_id' => $link->getOrderId(), 'outcome' => $result->outcome]);
    }

    /**
     * @param array{type: string, charge_id: ?string, refund_id: ?string} $event
     */
    private function refund(OrderLinkEntity $link, array $event): void
    {
        $context = Context::createCLIContext();
        if ($event['type'] === 'refund.failed') {
            if ($event['refund_id'] !== null) {
                $this->refunds->failed($link, $event['refund_id'], $context);
            }
        } elseif ($event['charge_id'] !== null) {
            $this->refunds->sync($link, $event['charge_id'], $event['refund_id'], $context);
        }
    }

    /**
     * @param array{type: string, session_id: ?string, charge_id: ?string} $event
     */
    private function settle(OrderLinkEntity $link, array $event): FinalizeResult
    {
        if ($event['charge_id'] !== null && (int) $link->getRenewalAttempt() > 0
            && str_starts_with($event['type'], 'charge.') && !\in_array($event['type'], Event::REFUND_TYPES, true)
        ) {
            // A renewal's charge, maybe one whose answer was lost, or that came after the customer paid by hand.
            $adopted = $this->renewals->adopt($link, $event['charge_id'], Context::createCLIContext());
            if ($adopted !== null) {
                return $adopted;
            }
        }
        $result = $this->settlement->settle($link->getOrderId(), 'webhook', null, $event['session_id']);
        if ($event['type'] === 'charge.pending' && $result->outcome === Outcome::PENDING && $event['session_id'] === $link->getSessionId()) {
            // A bank payment waits for its funds, for days: its session reads "open" meanwhile.
            $this->settlement->sessionProgress($link);
        }

        return $result;
    }

    /**
     * @param array{session_id: ?string, reference: ?string, order_ref: ?string, charge_id: ?string} $event
     */
    private function find(array $event, bool $refund): ?OrderLinkEntity
    {
        return ($refund ? $this->links->byCharge((string) $event['charge_id']) : $this->links->bySessionId((string) $event['session_id']))
            ?? $this->links->byReference((string) $event['reference'])
            ?? ($event['order_ref'] !== null && preg_match('/^[0-9a-f]{32}$/', $event['order_ref']) === 1 ? $this->links->forOrder($event['order_ref']) : null);
    }

    /**
     * @param array{id: string, type: string, attempts: int} $event
     * @param array<string, mixed> $context
     */
    private function retry(ProcessWebhookEvent $message, array $event, array $context, string $why): void
    {
        $wait = $this->queue->retryLater($event['id'], $event['attempts']);
        if ($wait !== null) {
            $this->logger->info($why . '; will retry', $context);
            $this->bus->dispatch($message, [new DelayStamp($wait * 1000)]);

            return;
        }
        $payment = \in_array($event['type'], ['payment_session.completed', 'charge.succeeded', 'hold.requires_capture', 'hold.succeeded', 'hold.captured', 'charge.pending'], true);
        $payment
            ? $this->logger->error($why . '; dropped after the last retry', $context)
            : $this->logger->info($why . '; dropped after the last retry', $context);
    }
}
