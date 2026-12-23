<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Webhook;

/**
 * A webhook event envelope: {"id", "type", "created", "data"}. Treat it only as a trigger:
 * the Finalizer re-reads the session from the API and never trusts $data.
 */
final class Event
{
    /**
     * Events that can change whether an order is paid: the ones a shop subscribes to.
     *
     * @var string[]
     */
    public const ORDER_PAYMENT_TYPES = ['payment_session.completed', 'payment_session.failed', 'charge.succeeded', 'charge.failed', 'charge.pending', 'hold.requires_capture', 'hold.succeeded', 'hold.captured', 'hold.failed', 'hold.canceled'];
    /**
     * Refund events, which plugins subscribe to as well: a refund made in the Pay.com dashboard is
     * recorded on the order, and one the bank refused after Pay.com accepted it is flagged there.
     *
     * @var string[]
     */
    public const REFUND_TYPES = ['charge.refunded', 'refund.succeeded', 'refund.failed'];
    /** @var string */
    public $id;
    /** @var string e.g. payment_session.completed, charge.succeeded, hold.canceled */
    public $type;
    /** @var string|null */
    public $created;
    /** @var array<string, mixed> */
    public $data;
    /**
     * Call only after SignatureVerifier::verify() on the same raw body.
     */
    public static function fromJson(string $rawBody): self
    {
        $decoded = json_decode($rawBody, \true);
        if (!\is_array($decoded) || !isset($decoded['id'], $decoded['type'])) {
            throw new \UnexpectedValueException('Webhook body is not a Pay.com event.');
        }
        $event = new self();
        $event->id = (string) $decoded['id'];
        $event->type = (string) $decoded['type'];
        $event->created = isset($decoded['created']) ? (string) $decoded['created'] : null;
        $event->data = isset($decoded['data']) && \is_array($decoded['data']) ? $decoded['data'] : [];
        return $event;
    }
    /** payment_session, charge, hold, refund, … */
    public function resource(): string
    {
        $dot = strpos($this->type, '.');
        return $dot === \false ? $this->type : substr($this->type, 0, $dot);
    }
    /**
     * The merchant reference, which a session passes on to the charge or hold it creates.
     * Plugins use it to find the order.
     */
    public function reference(): ?string
    {
        return isset($this->data['reference']) ? (string) $this->data['reference'] : null;
    }
    /** The order id the plugin put in session metadata, when the resource carries metadata. */
    public function orderId(): ?string
    {
        $metadata = $this->data['metadata'] ?? null;
        return \is_array($metadata) && isset($metadata['order_id']) ? (string) $metadata['order_id'] : null;
    }
    /** Events that can change whether an order is paid. */
    public function affectsOrderPayment(): bool
    {
        return \in_array($this->type, self::ORDER_PAYMENT_TYPES, \true);
    }
    /** A refund of one of the shop's charges. */
    public function affectsRefunds(): bool
    {
        return \in_array($this->type, self::REFUND_TYPES, \true);
    }
    /** A refund that was accepted, then failed: the customer did not get the money. */
    public function isRefundFailure(): bool
    {
        return $this->type === 'refund.failed';
    }
    /** The refund (rfnd_…) a refund event is about. */
    public function refundId(): ?string
    {
        $id = $this->resource() === 'refund' ? $this->data['id'] ?? null : null;
        return \is_string($id) && $id !== '' ? $id : null;
    }
    /** The charge (chrg_…) the event is about: the charge itself, or the one a refund or capture is of. */
    public function chargeId(): ?string
    {
        $id = $this->resource() === 'charge' ? $this->data['id'] ?? null : $this->data['charge'] ?? null;
        return \is_string($id) && $id !== '' ? $id : null;
    }
    /**
     * Failures: a shop should wait before acting on one (about 10 minutes), so a failure can't
     * undo an order whose retry succeeded meanwhile.
     */
    public function isFailure(): bool
    {
        return \in_array($this->type, ['payment_session.failed', 'charge.failed', 'hold.failed', 'hold.canceled'], \true);
    }
    /**
     * The payment session (ps_…) the event is about: the session itself, or the one a charge or
     * hold came from.
     */
    public function paymentSessionId(): ?string
    {
        if ($this->resource() === 'payment_session') {
            return isset($this->data['id']) && \is_string($this->data['id']) ? $this->data['id'] : null;
        }
        $session = $this->data['payment_session'] ?? null;
        if (\is_array($session)) {
            $session = $session['id'] ?? null;
        }
        return \is_string($session) && $session !== '' ? $session : null;
    }
}
