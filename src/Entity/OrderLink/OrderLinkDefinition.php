<?php

declare(strict_types=1);

namespace PayCom\Shopware\Entity\OrderLink;

use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\DateTimeField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\LongTextField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;

/**
 * pay_com_order_link: an order's Pay.com payment, one row per order. Its session, reference, the hash
 * of its return token, what the Finalizer decided (payment_state), the payment it recorded and its
 * amount, captures, refunds, voided payments, the payment a person must decide on, when the payment
 * was started, seen in progress and last checked, and the plugin's notes on the order.
 */
class OrderLinkDefinition extends EntityDefinition
{
    public const ENTITY_NAME = 'pay_com_order_link';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    public function getEntityClass(): string
    {
        return OrderLinkEntity::class;
    }

    public function getCollectionClass(): string
    {
        return OrderLinkCollection::class;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            (new FkField('order_id', 'orderId', OrderDefinition::class))->addFlags(new Required()),
            (new ReferenceVersionField(OrderDefinition::class))->addFlags(new Required()),
            new IdField('order_transaction_id', 'orderTransactionId'),
            new IdField('sales_channel_id', 'salesChannelId'),
            new StringField('session_id', 'sessionId', 64),
            new StringField('reference', 'reference', 255),
            new StringField('environment', 'environment', 32),
            new StringField('return_token_hash', 'returnTokenHash', 64),
            new StringField('customer_reference', 'customerReference', 128),
            new StringField('save_mode', 'saveMode', 16),
            new StringField('payment_state', 'paymentState', 32),
            new StringField('payment_id', 'paymentId', 64),
            new StringField('capture_charge_id', 'captureChargeId', 64),
            new StringField('renewal_charge_id', 'renewalChargeId', 64),
            new IntField('renewal_attempt', 'renewalAttempt'),
            new StringField('saved_payment_method', 'savedPaymentMethod', 64),
            new IdField('subscription_id', 'subscriptionId'),
            new JsonField('voided_payment_ids', 'voidedPaymentIds'),
            new JsonField('refunds', 'refunds'),
            new JsonField('notes', 'notes'),
            new LongTextField('review_reason', 'reviewReason'),
            new StringField('review_payment_id', 'reviewPaymentId', 64),
            new IntField('charged_amount', 'chargedAmount'),
            new IntField('accepted_amount', 'acceptedAmount'),
            new StringField('accepted_currency', 'acceptedCurrency', 3),
            new DateTimeField('payment_started_at', 'paymentStartedAt'),
            new DateTimeField('in_progress_since', 'inProgressSince'),
            new DateTimeField('capture_uncertain_at', 'captureUncertainAt'),
            new DateTimeField('checked_at', 'checkedAt'),
            new DateTimeField('closed_settled_at', 'closedSettledAt'),
            new OneToOneAssociationField('order', 'order_id', 'id', OrderDefinition::class, false),
        ]);
    }
}
