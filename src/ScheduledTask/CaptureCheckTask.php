<?php

declare(strict_types=1);

namespace PayCom\Shopware\ScheduledTask;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;

/** Hourly: shipped orders whose authorization the shipment couldn't capture ("Capture when the order ships"). */
class CaptureCheckTask extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'pay_com.capture_check';
    }

    public static function getDefaultInterval(): int
    {
        return 3600;
    }
}
