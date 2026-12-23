<?php

declare(strict_types=1);

namespace PayCom\Shopware\ScheduledTask;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;

/** Daily: the payment methods of each connected Pay.com account (AccountMethodLists::refreshAll()). */
class RefreshMethodsTask extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'pay_com.refresh_methods';
    }

    public static function getDefaultInterval(): int
    {
        return 86400;
    }
}
