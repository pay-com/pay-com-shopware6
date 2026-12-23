<?php

declare(strict_types=1);

namespace PayCom\Shopware\Webhook;

use Doctrine\DBAL\Connection;
use PayCom\Shopware\Vendor\Commerce\Webhook\Event;
use PayCom\Shopware\Entity\WebhookEvent\WebhookEventEntity;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * pay_com_webhook_event: each verified event kept once (unique event id, 3 days) with only the ids it
 * names. Written with plain SQL so a redelivery racing the first delivery inserts nothing.
 */
class EventQueue
{
    /** Minutes before each retry of an event whose order isn't found yet or whose processing failed. */
    public const RETRY_MINUTES = [1, 5, 15, 30, 60, 120];

    public const KEEP_DAYS = 3;

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @return string|null the new row's id, or null when the event was already received
     */
    public function receive(Event $event, ?string $salesChannelId, string $environment, int $delaySeconds): ?string
    {
        $id = Uuid::randomBytes();
        $inserted = $this->connection->executeStatement(
            'INSERT IGNORE INTO `pay_com_webhook_event`
                (`id`, `event_id`, `type`, `sales_channel_id`, `environment`, `session_id`, `charge_id`, `refund_id`, `reference`, `order_ref`, `status`, `attempts`, `process_after`, `created_at`)
             VALUES (:id, :event_id, :type, :sales_channel_id, :environment, :session_id, :charge_id, :refund_id, :reference, :order_ref, :status, 0, :process_after, :now)',
            [
                'id' => $id,
                'event_id' => $event->id,
                'type' => $event->type,
                'sales_channel_id' => $salesChannelId !== null ? Uuid::fromHexToBytes($salesChannelId) : null,
                'environment' => $environment,
                'session_id' => $event->paymentSessionId(),
                'charge_id' => $event->chargeId(),
                'refund_id' => $event->refundId(),
                'reference' => self::cut($event->reference(), 255),
                'order_ref' => self::cut($event->orderId(), 64),
                'status' => WebhookEventEntity::QUEUED,
                'process_after' => self::at(time() + $delaySeconds),
                'now' => self::at(time()),
            ]
        );

        return $inserted > 0 ? Uuid::fromBytesToHex($id) : null;
    }

    /**
     * @return array{id: string, event_id: string, type: string, sales_channel_id: ?string, environment: string, session_id: ?string, charge_id: ?string, refund_id: ?string, reference: ?string, order_ref: ?string, status: string, attempts: int, process_after: string}|null
     */
    public function find(string $eventId): ?array
    {
        return $this->row('`event_id` = :value', $eventId);
    }

    /**
     * @return array{id: string, event_id: string, type: string, sales_channel_id: ?string, environment: string, session_id: ?string, charge_id: ?string, refund_id: ?string, reference: ?string, order_ref: ?string, status: string, attempts: int, process_after: string}|null
     */
    public function get(string $id): ?array
    {
        return Uuid::isValid($id) ? $this->row('`id` = :value', Uuid::fromHexToBytes($id)) : null;
    }

    public function done(string $id, int $attempts): void
    {
        $this->update($id, ['status' => WebhookEventEntity::DONE, 'attempts' => $attempts + 1]);
    }

    /**
     * @return int|null seconds until the next try, or null when the event was dropped after the last
     */
    public function retryLater(string $id, int $attempts): ?int
    {
        $minutes = self::RETRY_MINUTES[$attempts] ?? null;
        if ($minutes === null) {
            $this->update($id, ['status' => WebhookEventEntity::DROPPED, 'attempts' => $attempts + 1]);

            return null;
        }
        $this->update($id, ['attempts' => $attempts + 1, 'process_after' => self::at(time() + $minutes * 60)]);

        return $minutes * 60;
    }

    /**
     * Queued events whose time came a while ago: their message was lost (a worker restarted).
     *
     * @return list<string> row ids
     */
    public function overdue(int $graceSeconds, int $limit): array
    {
        $rows = $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(`id`)) FROM `pay_com_webhook_event` WHERE `status` = :status AND `process_after` < :before ORDER BY `process_after` LIMIT ' . max(1, $limit),
            ['status' => WebhookEventEntity::QUEUED, 'before' => self::at(time() - $graceSeconds)]
        );

        return array_values(array_map('strval', $rows));
    }

    public function purge(): int
    {
        return (int) $this->connection->executeStatement(
            'DELETE FROM `pay_com_webhook_event` WHERE `created_at` < :before',
            ['before' => self::at(time() - self::KEEP_DAYS * 86400)]
        );
    }

    /**
     * @param array<string, int|string> $fields
     */
    private function update(string $id, array $fields): void
    {
        $fields['updated_at'] = self::at(time());
        $this->connection->update('pay_com_webhook_event', $fields, ['id' => Uuid::fromHexToBytes($id)]);
    }

    /**
     * @return array{id: string, event_id: string, type: string, sales_channel_id: ?string, environment: string, session_id: ?string, charge_id: ?string, refund_id: ?string, reference: ?string, order_ref: ?string, status: string, attempts: int, process_after: string}|null
     */
    private function row(string $where, string $value): ?array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM `pay_com_webhook_event` WHERE ' . $where . ' LIMIT 1', ['value' => $value]);
        if ($row === false) {
            return null;
        }
        $nullable = static fn (mixed $v): ?string => $v === null || $v === '' ? null : (string) $v;

        return [
            'id' => Uuid::fromBytesToHex((string) $row['id']),
            'event_id' => (string) $row['event_id'],
            'type' => (string) $row['type'],
            'sales_channel_id' => $row['sales_channel_id'] !== null ? Uuid::fromBytesToHex((string) $row['sales_channel_id']) : null,
            'environment' => (string) $row['environment'],
            'session_id' => $nullable($row['session_id']),
            'charge_id' => $nullable($row['charge_id']),
            'refund_id' => $nullable($row['refund_id']),
            'reference' => $nullable($row['reference']),
            'order_ref' => $nullable($row['order_ref']),
            'status' => (string) $row['status'],
            'attempts' => (int) $row['attempts'],
            'process_after' => (string) $row['process_after'],
        ];
    }

    private static function at(int $time): string
    {
        return gmdate('Y-m-d H:i:s.000', $time);
    }

    private static function cut(?string $value, int $length): ?string
    {
        return $value === null ? null : substr($value, 0, $length);
    }
}
