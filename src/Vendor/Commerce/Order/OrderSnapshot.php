<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Order;

/**
 * What the finalizer needs to know about an order, read fresh inside the lock.
 */
final class OrderSnapshot
{
    /** @var string */
    public $id;
    /** @var string the value sent as the session's reference */
    public $reference;
    /** @var int order total in minor units */
    public $amount;
    /** @var string lower-case ISO 4217 */
    public $currency;
    /** @var string one of OrderState::* */
    public $state;
    /** @var string|null ps_… linked to this order */
    public $sessionId;
    /** @var string|null chrg_… or hld_… recorded when the order was marked paid or authorized */
    public $paymentId;
    /** @var string[] payments already refunded or cancelled because they arrived for a closed order */
    public $voidedPaymentIds;
    /**
     * @var string|null chrg_… the shop created server to server for this order (a merchant-initiated
     *                  renewal), when the order has no session. finalize() reads it instead.
     */
    public $chargeId;
    /**
     * @var string|null ss_… on an order with nothing to pay now (a free trial) whose card the customer
     *                  saves instead, when the order has no payment session. finalize() reads it
     *                  when the platform's OrderGateway is also a SetupOrderGateway.
     */
    public $setupSessionId;
    /** @var string|null the customer_reference_id the order's sessions were created for */
    public $customerReference;
    /**
     * @var string|null chrg_… or hld_… the last markNeedsReview() was about. Until a person decides
     *                  (accepts it, refunds it, reopens the order), finalize() leaves the order alone.
     *                  Still set after they accepted a disputed payment, or the dispute would be raised
     *                  again; a dispute opened after they accepted it for another reason is not.
     */
    public $reviewPaymentId;
    /**
     * @var string[] other references this order's payments were created with: a platform that gives
     *               each attempt of a renewal its own. Without them a late payment on an earlier one
     *               isn't recognised as this order's.
     */
    public $otherReferences;
    /**
     * @var string|null metadata.order_key of the order's payments: a value no other order has, in no
     *                  other shop (a hash of a random key the platform gives each order). Webhooks
     *                  reach every shop on a Pay.com account, and two shops can use the same order
     *                  numbers: without it, one would take or refund the other's payment. Null only
     *                  where the order's id or reference is random already.
     */
    public $key;
    /**
     * @param string[] $voidedPaymentIds
     * @param string[] $otherReferences
     */
    public function __construct(string $id, string $reference, int $amount, string $currency, string $state, ?string $sessionId, ?string $paymentId = null, array $voidedPaymentIds = [], ?string $chargeId = null, ?string $setupSessionId = null, ?string $customerReference = null, ?string $reviewPaymentId = null, array $otherReferences = [], ?string $key = null)
    {
        $this->id = $id;
        $this->reference = $reference;
        $this->amount = $amount;
        $this->currency = strtolower($currency);
        $this->state = $state;
        $this->sessionId = $sessionId;
        $this->paymentId = $paymentId;
        $this->voidedPaymentIds = $voidedPaymentIds;
        $this->chargeId = $chargeId;
        $this->setupSessionId = $setupSessionId;
        $this->customerReference = $customerReference;
        $this->reviewPaymentId = $reviewPaymentId;
        $this->otherReferences = $otherReferences;
        $this->key = $key;
    }
    /**
     * What tells the order's payments from any other's; every session and charge carries it as metadata.
     *
     * @return array<string, string>
     */
    public function metadata(): array
    {
        return ['order_id' => $this->id] + ($this->key !== null && $this->key !== '' ? ['order_key' => $this->key] : []);
    }
    /**
     * Why a payment with this metadata isn't the order's, or null.
     *
     * @param array<string, mixed> $metadata
     */
    public function metadataProblem(array $metadata): ?string
    {
        foreach ($this->metadata() as $name => $value) {
            if (!isset($metadata[$name]) || !\is_scalar($metadata[$name]) || (string) $metadata[$name] !== $value) {
                return $name === 'order_id' ? 'metadata does not name this order.' : 'metadata names an order of another shop.';
            }
        }
        return null;
    }
    /** Whether a payment with this reference can be this order's; its metadata has to name the order too. */
    public function hasReference(?string $reference): bool
    {
        return $reference !== null && $reference !== '' && ($reference === $this->reference || \in_array($reference, $this->otherReferences, \true));
    }
}
