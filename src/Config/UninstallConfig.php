<?php

declare(strict_types=1);

namespace PayCom\Shopware\Config;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ConfigJsonField;

/**
 * The plugin's config while it is being uninstalled. Shopware deactivates a plugin first, and its
 * config service leaves out what belongs to a deactivated plugin, so this reads the table itself.
 */
final class UninstallConfig
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /** A sales channel's value, else all sales channels', as SystemConfigService::get() answers. */
    public function get(string $key, ?string $salesChannelId): mixed
    {
        $value = $this->connection->fetchOne(
            'SELECT `configuration_value` FROM `system_config`
             WHERE `configuration_key` = :key AND (`sales_channel_id` IS NULL OR `sales_channel_id` = UNHEX(:channel))
             ORDER BY `sales_channel_id` DESC LIMIT 1',
            ['key' => $key, 'channel' => $salesChannelId ?? '']
        );
        $decoded = \is_string($value) ? json_decode($value, true) : null;

        return \is_array($decoded) ? $decoded[ConfigJsonField::STORAGE_KEY] ?? null : null;
    }
}
