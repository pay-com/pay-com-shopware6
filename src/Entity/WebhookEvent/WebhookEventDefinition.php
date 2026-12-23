<?php

declare(strict_types=1);

namespace PayCom\Shopware\Entity\WebhookEvent;

use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\DateTimeField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;

/**
 * pay_com_webhook_event: each verified webhook event once (unique event_id, kept 3 days), with only
 * the ids it names, never its body: the handler reads everything else from the API.
 */
class WebhookEventDefinition extends EntityDefinition
{
    public const ENTITY_NAME = 'pay_com_webhook_event';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    public function getEntityClass(): string
    {
        return WebhookEventEntity::class;
    }

    public function getCollectionClass(): string
    {
        return WebhookEventCollection::class;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            (new StringField('event_id', 'eventId', 128))->addFlags(new Required()),
            (new StringField('type', 'type', 64))->addFlags(new Required()),
            new IdField('sales_channel_id', 'salesChannelId'),
            new StringField('environment', 'environment', 16),
            new StringField('session_id', 'sessionId', 64),
            new StringField('charge_id', 'chargeId', 64),
            new StringField('refund_id', 'refundId', 64),
            new StringField('reference', 'reference', 255),
            new StringField('order_ref', 'orderRef', 64),
            (new StringField('status', 'status', 16))->addFlags(new Required()),
            (new IntField('attempts', 'attempts'))->addFlags(new Required()),
            new DateTimeField('process_after', 'processAfter'),
        ]);
    }
}
