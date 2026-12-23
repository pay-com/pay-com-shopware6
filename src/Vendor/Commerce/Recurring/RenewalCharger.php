<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Recurring;

use PayCom\Shopware\Vendor\Commerce\Api\ApiException;
use PayCom\Shopware\Vendor\Commerce\Api\Client;
use PayCom\Shopware\Vendor\Commerce\Api\TransportException;
use PayCom\Shopware\Vendor\Commerce\Finalizer\FinalizeResult;
use PayCom\Shopware\Vendor\Commerce\Finalizer\Finalizer;
use PayCom\Shopware\Vendor\Commerce\Finalizer\Outcome;
use PayCom\Shopware\Vendor\Commerce\Order\OrderGateway;
use PayCom\Shopware\Vendor\Commerce\Order\OrderSnapshot;
use PayCom\Shopware\Vendor\Commerce\Order\OrderState;
use PayCom\Shopware\Vendor\Commerce\Support\Logger;
use PayCom\Shopware\Vendor\Commerce\Support\Redact;
/**
 * Charges a renewal order with the customer's saved payment method, server to server, without
 * the customer: a merchant-initiated charge (POST /charges with payment_method,
 * customer_reference_id and off_session). Order first, as everywhere: the platform has created
 * the pending renewal order and set its reference before calling charge(). The charge carries
 * the order's reference and metadata.order_id, is recorded on the order, and then Finalizer
 * reads it back from the API and decides, exactly as for a session.
 *
 * One attempt is one idempotency key (renewal-<shop>-<order>-<attempt>). An attempt whose
 * answer was lost (timeout) is recovered by recover(): Pay.com repeats its first answer to a key for
 * 24 hours, so sending the attempt again with the same key returns its charge, and the customer is
 * never charged twice for one attempt. Most accounts can't look a charge up by its reference, so
 * after that time only a person can tell whether the customer was charged. The charge's webhook
 * brings it sooner: adopt(). Several shops can share one Pay.com account, so the key carries the
 * shop's scope and a charge found another way must carry the metadata this shop sent.
 */
final class RenewalCharger
{
    /** Pay.com repeats its answer to an idempotency key for 24 hours; an hour less, to be safe. */
    private const SAME_KEY_SECONDS = 82800;
    /** @var Client */
    private $client;
    /** @var Finalizer */
    private $finalizer;
    /** @var OrderGateway */
    private $orders;
    /** @var Logger */
    private $logger;
    /** @var string */
    private $keyScope;
    /**
     * @param string $keyScope tells this shop's idempotency keys apart from other shops' on the
     *                         same Pay.com account, for example a hash of the shop's URL.
     */
    public function __construct(Client $client, Finalizer $finalizer, OrderGateway $orders, Logger $logger, string $keyScope = '')
    {
        $this->client = $client;
        $this->finalizer = $finalizer;
        $this->orders = $orders;
        $this->logger = $logger;
        $this->keyScope = $keyScope;
    }
    /**
     * @param int                   $attempt     1 for an order's first try; the platform adds one per retry.
     * @param array<string, string> $metadata    extra metadata; the order's own is always set.
     */
    public function charge(OrderSnapshot $order, string $paymentMethodId, string $customerReferenceId, int $attempt, string $description, array $metadata = []): FinalizeResult
    {
        if ($order->state !== OrderState::PENDING) {
            return new FinalizeResult(Outcome::ALREADY_FINAL, 'The renewal order is ' . $order->state . '; nothing to charge.');
        }
        if ($order->chargeId !== null && $order->chargeId !== '') {
            // This attempt already has its charge: only decide.
            return $this->finalizer->finalize($order, 'renewal');
        }
        if ($order->reference === '' || $order->amount <= 0) {
            return $this->fail($order, 'The renewal order has no reference or amount to charge.');
        }
        try {
            $charge = $this->client->createCharge(['amount' => $order->amount, 'currency' => $order->currency, 'payment_method' => $paymentMethodId, 'customer_reference_id' => $customerReferenceId, 'off_session' => \true, 'reference' => $order->reference, 'description' => $description, 'metadata' => array_merge($metadata, $order->metadata())], $this->idempotencyKey($order, $attempt));
            $chargeId = isset($charge['id']) ? (string) $charge['id'] : '';
        } catch (ApiException $e) {
            $chargeId = (string) $e->chargeId();
            if ($chargeId === '') {
                if ($e->isIdempotencyMismatch()) {
                    // This attempt was sent before, with other details (an edited total, another card):
                    // that one may have charged the customer.
                    return $this->unconfirmed($order);
                }
                if ($e->isRetryable()) {
                    return $this->later($order, 'Pay.com answered ' . $e->httpStatus() . '.');
                }
                return $this->fail($order, Redact::text($e->getMessage()));
            }
        } catch (TransportException $e) {
            return $this->later($order, $e->getMessage());
        }
        if ($chargeId === '') {
            return $this->later($order, 'Pay.com did not return a charge.');
        }
        return $this->decide($order, $chargeId);
    }
    /**
     * An attempt whose answer never arrived, for the reconciler: asks for its charge again. Call it
     * with the same arguments the attempt had, the total included.
     *
     * @param array<string, string> $metadata
     * @param int                   $attemptAgeSeconds how long ago the attempt was first sent
     */
    public function recover(OrderSnapshot $order, string $paymentMethodId, string $customerReferenceId, int $attempt, string $description, array $metadata, int $attemptAgeSeconds): FinalizeResult
    {
        if ($order->state !== OrderState::PENDING || $order->chargeId !== null && $order->chargeId !== '') {
            return $this->finalizer->finalize($order, 'renewal_recovery');
        }
        try {
            $charge = $this->client->getChargeByReference($order->reference);
            if (isset($charge['id']) && self::sentBy($charge, array_merge($metadata, $order->metadata()))) {
                return $this->decide($order, (string) $charge['id']);
            }
        } catch (ApiException $e) {
            if ($e->isRetryable()) {
                return $this->later($order, 'Pay.com answered ' . $e->httpStatus() . '.');
            }
            // This account can't look one up, or there is none to show: Pay.com also says so of a charge
            // that ended in an error, which the provider may have made.
        } catch (TransportException $e) {
            return $this->later($order, $e->getMessage());
        }
        if ($attemptAgeSeconds >= self::SAME_KEY_SECONDS) {
            // The same key would make a new charge by now.
            return $this->unconfirmed($order);
        }
        return $this->charge($order, $paymentMethodId, $customerReferenceId, $attempt, $description, $metadata);
    }
    /**
     * A webhook brought a charge of a renewal order (charge.*, no session of the order): when it took
     * money, record it on the order and decide. Whichever attempt it was, and also when the customer
     * opened the payment page meanwhile: a second payment is given back. Returns null when the charge
     * isn't this order's.
     *
     * @param array<string, string> $metadata the extra metadata this shop's renewals carry
     */
    public function adopt(OrderSnapshot $order, string $chargeId, array $metadata = []): ?FinalizeResult
    {
        if ($order->chargeId === $chargeId) {
            return $this->finalizer->finalize($order, 'webhook');
        }
        $charge = $this->client->getCharge($chargeId);
        if (!$order->hasReference(isset($charge['reference']) ? (string) $charge['reference'] : null) || !self::sentBy($charge, array_merge($metadata, $order->metadata()))) {
            return null;
        }
        $session = $charge['payment_session'] ?? null;
        $session = \is_array($session) ? $session['id'] ?? null : $session;
        if (\is_string($session) && $session !== '') {
            // The customer paid it themselves.
            return $this->finalizer->finalize($order, 'webhook', $session);
        }
        if (!\in_array($charge['status'] ?? null, ['succeeded', 'pending', 'succeeded_partially'], \true)) {
            // Declined: maybe an earlier attempt's, so it says nothing about the one the order waits
            // for. recover() reads that one's own answer.
            return new FinalizeResult(Outcome::PENDING, 'An attempt to charge the renewal was declined.', $chargeId);
        }
        $recorded = $order->chargeId;
        $taken = \false;
        try {
            $result = $this->decide($order, $chargeId);
            $taken = \in_array($result->outcome, [Outcome::PAID, Outcome::PROCESSING, Outcome::ALREADY_FINAL], \true);
            return $result;
        } finally {
            if (!$taken && $recorded !== null && $recorded !== '') {
                // It was a second payment, given back or still to be: the order keeps the first.
                $this->orders->recordCharge($order, $recorded);
            }
        }
    }
    public function idempotencyKey(OrderSnapshot $order, int $attempt): string
    {
        return 'renewal-' . ($this->keyScope !== '' ? $this->keyScope . '-' : '') . $order->id . '-' . max(1, $attempt);
    }
    /**
     * Whether a charge carries the metadata this shop sends with its renewals: another shop on
     * the same account can have an order with the same number and reference.
     *
     * @param array<string, mixed>  $charge
     * @param array<string, string> $expected
     */
    public static function sentBy(array $charge, array $expected): bool
    {
        $metadata = isset($charge['metadata']) && \is_array($charge['metadata']) ? $charge['metadata'] : [];
        foreach ($expected as $key => $value) {
            if (!isset($metadata[$key]) || (string) $metadata[$key] !== (string) $value) {
                return \false;
            }
        }
        return \true;
    }
    private function decide(OrderSnapshot $order, string $chargeId): FinalizeResult
    {
        $this->orders->recordCharge($order, $chargeId);
        $order->chargeId = $chargeId;
        return $this->finalizer->finalize($order, 'renewal');
    }
    /** Only a person can tell whether the customer was charged. */
    private function unconfirmed(OrderSnapshot $order): FinalizeResult
    {
        $reason = sprintf('Pay.com never confirmed the renewal charge. Look for a payment with reference %s in the Pay.com dashboard before charging again.', $order->reference);
        $this->orders->markNeedsReview($order, $reason);
        return new FinalizeResult(Outcome::NEEDS_REVIEW, $reason);
    }
    private function fail(OrderSnapshot $order, string $reason): FinalizeResult
    {
        $this->orders->markFailed($order, $reason);
        return new FinalizeResult(Outcome::FAILED, $reason);
    }
    /** No answer about this attempt yet: the order stays pending for the reconciler. */
    private function later(OrderSnapshot $order, string $why): FinalizeResult
    {
        $this->logger->warning('Pay.com renewal charge has no answer yet', ['order_id' => $order->id, 'reason' => $why]);
        return new FinalizeResult(Outcome::PENDING, 'The renewal charge has no answer yet; it is checked again later.');
    }
}
