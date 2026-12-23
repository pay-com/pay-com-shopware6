<?php

declare(strict_types=1);

namespace PayCom\Shopware\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * The plugin's tables: the order link, webhook events, saved cards, the shopper's checkout session and
 * the lock table Symfony Lock's database store uses.
 */
class Migration1763800000PayComTables extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1763800000;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `pay_com_order_link` (
                `id` BINARY(16) NOT NULL,
                `order_id` BINARY(16) NOT NULL,
                `order_version_id` BINARY(16) NOT NULL,
                `order_transaction_id` BINARY(16) NULL,
                `sales_channel_id` BINARY(16) NULL,
                `session_id` VARCHAR(64) NULL,
                `reference` VARCHAR(255) NULL,
                `environment` VARCHAR(32) NULL,
                `return_token_hash` VARCHAR(64) NULL,
                `customer_reference` VARCHAR(128) NULL,
                `save_mode` VARCHAR(16) NULL,
                `payment_state` VARCHAR(32) NULL,
                `payment_id` VARCHAR(64) NULL,
                `capture_charge_id` VARCHAR(64) NULL,
                `renewal_charge_id` VARCHAR(64) NULL,
                `saved_payment_method` VARCHAR(64) NULL,
                `subscription_id` BINARY(16) NULL,
                `voided_payment_ids` JSON NULL,
                `refunds` JSON NULL,
                `notes` JSON NULL,
                `review_reason` LONGTEXT NULL,
                `accepted_amount` INT NULL,
                `accepted_currency` VARCHAR(3) NULL,
                `closed_settled_at` DATETIME(3) NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq.pay_com_order_link.order` (`order_id`, `order_version_id`),
                KEY `idx.pay_com_order_link.session` (`session_id`),
                KEY `idx.pay_com_order_link.reference` (`reference`),
                KEY `idx.pay_com_order_link.token` (`return_token_hash`),
                KEY `idx.pay_com_order_link.payment` (`payment_id`),
                KEY `idx.pay_com_order_link.capture` (`capture_charge_id`),
                KEY `idx.pay_com_order_link.state` (`payment_state`, `created_at`),
                KEY `idx.pay_com_order_link.subscription` (`subscription_id`),
                CONSTRAINT `json.pay_com_order_link.voided_payment_ids` CHECK (JSON_VALID(`voided_payment_ids`)),
                CONSTRAINT `json.pay_com_order_link.refunds` CHECK (JSON_VALID(`refunds`)),
                CONSTRAINT `json.pay_com_order_link.notes` CHECK (JSON_VALID(`notes`)),
                CONSTRAINT `fk.pay_com_order_link.order_id` FOREIGN KEY (`order_id`, `order_version_id`)
                    REFERENCES `order` (`id`, `version_id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `pay_com_webhook_event` (
                `id` BINARY(16) NOT NULL,
                `event_id` VARCHAR(128) NOT NULL,
                `type` VARCHAR(64) NOT NULL,
                `sales_channel_id` BINARY(16) NULL,
                `environment` VARCHAR(16) NULL,
                `session_id` VARCHAR(64) NULL,
                `charge_id` VARCHAR(64) NULL,
                `reference` VARCHAR(255) NULL,
                `order_ref` VARCHAR(64) NULL,
                `status` VARCHAR(16) NOT NULL,
                `attempts` INT NOT NULL DEFAULT 0,
                `process_after` DATETIME(3) NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq.pay_com_webhook_event.event_id` (`event_id`),
                KEY `idx.pay_com_webhook_event.due` (`status`, `process_after`),
                KEY `idx.pay_com_webhook_event.created` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `pay_com_saved_card` (
                `id` BINARY(16) NOT NULL,
                `customer_id` BINARY(16) NOT NULL,
                `payment_method_id` VARCHAR(64) NOT NULL,
                `customer_reference` VARCHAR(128) NOT NULL,
                `environment` VARCHAR(32) NOT NULL,
                `brand` VARCHAR(32) NULL,
                `last4` VARCHAR(4) NULL,
                `exp_month` INT NULL,
                `exp_year` INT NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq.pay_com_saved_card.method` (`customer_id`, `payment_method_id`),
                CONSTRAINT `fk.pay_com_saved_card.customer_id` FOREIGN KEY (`customer_id`)
                    REFERENCES `customer` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        // The session a shopper's checkout (or a product page's express buttons) shows, per context
        // token (hashed); its client secret and return token are sealed.
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `pay_com_cart_session` (
                `token_hash` VARCHAR(64) NOT NULL,
                `slot` VARCHAR(16) NOT NULL,
                `data` LONGTEXT NOT NULL,
                `updated_at` DATETIME(3) NOT NULL,
                PRIMARY KEY (`token_hash`, `slot`),
                KEY `idx.pay_com_cart_session.updated` (`updated_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        // Symfony Lock's DoctrineDbalStore (the per-order finalize lock).
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `pay_com_lock` (
                `key_id` VARCHAR(64) NOT NULL,
                `key_token` VARCHAR(44) NOT NULL,
                `key_expiration` INT UNSIGNED NOT NULL,
                PRIMARY KEY (`key_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
