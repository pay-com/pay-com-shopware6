<?php

declare(strict_types=1);

namespace PayCom\Shopware\Webhook;

use PayCom\Shopware\Vendor\Commerce\Api\Environment;
use PayCom\Shopware\Vendor\Commerce\Webhook\Event;
use PayCom\Shopware\Vendor\Commerce\Webhook\InvalidSignature;
use PayCom\Shopware\Vendor\Commerce\Webhook\SignatureVerifier;
use PayCom\Shopware\Config\Credentials;
use PayCom\Shopware\Support\Logger;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * A webhook delivery: verify Pay-Signature with the endpoint's current and previous secrets (the
 * signature is the authentication; no timestamp window, the event id is the replay protection),
 * keep the event once, then hand its id to Messenger. Failure events wait 10 minutes, so they can't
 * undo an order whose retry succeeded.
 */
class WebhookReceiver
{
    public const FAILURE_DELAY_SECONDS = 600;

    public function __construct(
        private readonly Credentials $credentials,
        private readonly EventQueue $queue,
        private readonly MessageBusInterface $bus,
        private readonly Logger $logger,
    ) {
    }

    /**
     * @return array{int, array<string, mixed>} HTTP status and JSON body
     */
    public function receive(?string $salesChannelId, string $environment, string $signature, string $body): array
    {
        if (!Environment::isValid($environment)) {
            return [404, ['error' => 'unknown endpoint']];
        }
        $secrets = $this->credentials->webhookSecrets($environment, $salesChannelId);
        if ($secrets === []) {
            return [500, ['error' => 'webhook secret not configured']];
        }

        try {
            (new SignatureVerifier($secrets))->verify($signature, $body);
            $event = Event::fromJson($body);
        } catch (InvalidSignature|\UnexpectedValueException $e) {
            $this->logger->warning('Rejected Pay.com webhook', ['error' => $e->getMessage()]);

            return [400, ['error' => 'invalid signature']];
        }
        if (!$event->affectsOrderPayment() && !$event->affectsRefunds()) {
            return [200, ['received' => true]];
        }

        $delay = $event->isFailure() ? self::FAILURE_DELAY_SECONDS : 0;
        $id = $this->queue->receive($event, $salesChannelId, $environment, $delay);
        if ($id === null) {
            $known = $this->queue->find($event->id);
            // Pay.com sent it again while it waits for its order: try it now (never a failure early).
            if ($known === null || $known['status'] !== 'queued' || $event->isFailure()) {
                return [200, ['received' => true, 'duplicate' => true]];
            }
            $id = $known['id'];
        }
        $this->bus->dispatch(new ProcessWebhookEvent($id), $delay > 0 ? [new DelayStamp($delay * 1000)] : []);

        return [200, ['received' => true, 'queued' => true]];
    }
}
