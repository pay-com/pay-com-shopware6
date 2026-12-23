<?php

declare(strict_types=1);

namespace PayCom\Shopware\Webhook;

use Shopware\Core\Framework\MessageQueue\AsyncMessageInterface;

/** Process one stored webhook event (pay_com_webhook_event's id): only the id is queued, never the body. */
class ProcessWebhookEvent implements AsyncMessageInterface
{
    public function __construct(public readonly string $eventRowId)
    {
    }
}
