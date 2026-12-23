<?php

declare(strict_types=1);

namespace PayCom\Shopware\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * What the order link needs to follow a payment that takes days: when it was started, when it was
 * seen in progress and when it was last checked; the amount charged and the payment under review; the
 * renewal attempt; and the refund a webhook event is about.
 */
class Migration1797900000PaymentsInProgress extends MigrationStep
{
    private const LINK_COLUMNS = [
        'review_payment_id' => 'VARCHAR(64) NULL',
        'charged_amount' => 'BIGINT NULL',
        'payment_started_at' => 'DATETIME(3) NULL',
        'in_progress_since' => 'DATETIME(3) NULL',
        'renewal_attempt' => 'INT NULL',
        'capture_uncertain_at' => 'DATETIME(3) NULL',
        'checked_at' => 'DATETIME(3) NULL',
    ];

    public function getCreationTimestamp(): int
    {
        return 1797900000;
    }

    public function update(Connection $connection): void
    {
        foreach (self::LINK_COLUMNS as $column => $type) {
            $this->add($connection, 'pay_com_order_link', $column, $type);
        }
        $this->add($connection, 'pay_com_webhook_event', 'refund_id', 'VARCHAR(64) NULL');
        $connection->executeStatement('UPDATE `pay_com_order_link` SET `payment_started_at` = `created_at` WHERE `payment_started_at` IS NULL');
        if (!$this->indexExists($connection, 'pay_com_order_link', 'idx.pay_com_order_link.check')) {
            $connection->executeStatement('ALTER TABLE `pay_com_order_link` ADD KEY `idx.pay_com_order_link.check` (`payment_state`, `checked_at`)');
        }
    }

    private function add(Connection $connection, string $table, string $column, string $type): void
    {
        $known = $connection->fetchOne('SHOW COLUMNS FROM `' . $table . '` WHERE `Field` = :column', ['column' => $column]);
        if ($known === false) {
            $connection->executeStatement(\sprintf('ALTER TABLE `%s` ADD COLUMN `%s` %s', $table, $column, $type));
        }
    }
}
