<?php

declare(strict_types=1);

namespace PayCom\Shopware\ScheduledTask;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;

/** Every 15 minutes: orders whose shopper never came back and whose webhook never arrived. */
class ReconcileTask extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'pay_com.reconcile';
    }

    public static function getDefaultInterval(): int
    {
        return 900;
    }
}
