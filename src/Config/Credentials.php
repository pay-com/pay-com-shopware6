<?php

declare(strict_types=1);

namespace PayCom\Shopware\Config;

use PayCom\Shopware\Vendor\Commerce\Api\Environment;
use PayCom\Shopware\Vendor\Commerce\Connect\Connection;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * API keys and webhook secrets, per stack, environment and scope (all sales channels, or one).
 *
 * Each scope keeps one record per stack and environment in Shopware's system config
 * (`PayDotComPayments.credentials.<stack>.<environment>`): a sales channel with a record of its own uses
 * it whole, any other inherits the record of all sales channels, so a key never pairs with another
 * scope's webhook secret. Secrets in it are sealed (SecretStore); nothing in it is ever shown, only
 * the last four characters.
 */
class Credentials
{
    public const API_KEY = 'api_key';
    public const WEBHOOK_SECRET = 'webhook_secret';
    public const WEBHOOK_SECRET_PREVIOUS = 'webhook_secret_previous';

    public const SOURCE_CONNECT = 'connect';
    public const SOURCE_MANUAL = 'manual';

    /** Pay.com retries an event for about a day with its original signature. */
    public const REPLACED_SECRET_KEPT_FOR = 86400;

    private const SEALED = [self::API_KEY, self::WEBHOOK_SECRET, self::WEBHOOK_SECRET_PREVIOUS];

    private const DOMAIN = 'PayDotComPayments.credentials';

    /** @var \Closure(): int */
    private \Closure $now;

    /** @var array<string, array<string, mixed>> records read in this request */
    private array $memo = [];

    /**
     * @param (\Closure(string, ?string): mixed)|null $read reads a config key for a sales channel, when
     *                                                      Shopware's config service can't (see UninstallConfig)
     */
    public function __construct(
        private readonly SystemConfigService $systemConfig,
        private readonly SecretStore $secrets,
        private readonly Deployment $deployment,
        ?\Closure $now = null,
        private readonly ?\Closure $read = null,
    ) {
        $this->now = $now ?? static fn (): int => time();
    }

    /**
     * The scope whose record applies to a sales channel: its own, or all sales channels' (null).
     */
    public function effectiveScope(string $environment, ?string $salesChannelId): ?string
    {
        $scope = $this->record($environment, $salesChannelId)['scope'] ?? null;

        return \is_string($scope) ? $scope : null;
    }

    /** Whether this exact scope has a record of its own (a sales channel's, not inherited). */
    public function hasOwn(string $environment, ?string $scope): bool
    {
        return $this->own($environment, $scope) !== [];
    }

    public function get(string $environment, string $field, ?string $salesChannelId): string
    {
        $value = $this->record($environment, $salesChannelId)[$field] ?? '';
        if (!\is_string($value) || $value === '') {
            return '';
        }

        return \in_array($field, self::SEALED, true) ? trim($this->secrets->open($value)) : $value;
    }

    /** A secret is stored but can't be read: sealed with other key material (a copied database). */
    public function unreadable(string $environment, string $field, ?string $salesChannelId): bool
    {
        $raw = $this->record($environment, $salesChannelId)[$field] ?? '';

        return \is_string($raw) && $raw !== '' && $this->get($environment, $field, $salesChannelId) === '';
    }

    public function hint(string $environment, string $field, ?string $salesChannelId): string
    {
        $value = $this->get($environment, $field, $salesChannelId);

        return \strlen($value) >= 12 ? substr($value, -4) : '';
    }

    public function keySource(string $environment, ?string $salesChannelId): string
    {
        $record = $this->record($environment, $salesChannelId);
        if (($record[self::API_KEY] ?? '') === '') {
            return '';
        }

        return ($record['key_source'] ?? '') === self::SOURCE_CONNECT ? self::SOURCE_CONNECT : self::SOURCE_MANUAL;
    }

    /**
     * What Connect returned about the key (workspace, merchant), without the key.
     *
     * @return array<string, mixed>|null
     */
    public function connection(string $environment, ?string $salesChannelId): ?array
    {
        if ($this->keySource($environment, $salesChannelId) !== self::SOURCE_CONNECT) {
            return null;
        }
        $connection = $this->record($environment, $salesChannelId)['connection'] ?? null;

        return \is_array($connection) ? $connection : null;
    }

    public function saveConnection(string $environment, Connection $connection, ?string $scope, string $site): void
    {
        $apiKey = trim((string) $connection->apiKey);
        if ($apiKey === '') {
            throw new \InvalidArgumentException('The connection has no API key.');
        }
        $this->change($environment, $scope, function (array $record) use ($connection, $apiKey, $site): array {
            $record[self::API_KEY] = $this->secrets->seal($apiKey);
            $record['key_source'] = self::SOURCE_CONNECT;
            $record['connection'] = $connection->withoutKey()->toArray();
            $record['key_site'] = $site;

            return $record;
        });
    }

    /** A key typed in the admin (checked against the API before). Replaces a Connect key. */
    public function saveManualKey(string $environment, string $apiKey, ?string $scope, string $site): void
    {
        $apiKey = trim($apiKey);
        if ($apiKey === '') {
            throw new \InvalidArgumentException('Empty API key.');
        }
        $this->change($environment, $scope, function (array $record) use ($apiKey, $site): array {
            $record[self::API_KEY] = $this->secrets->seal($apiKey);
            $record['key_source'] = self::SOURCE_MANUAL;
            unset($record['connection']);
            $record['key_site'] = $site;

            return $record;
        });
    }

    /** A signing secret typed in the admin, for an endpoint the merchant manages themselves. */
    public function saveWebhookSecret(string $environment, string $secret, ?string $scope): void
    {
        $secret = trim($secret);
        if ($secret === '') {
            throw new \InvalidArgumentException('Empty webhook secret.');
        }
        $this->change($environment, $scope, function (array $record) use ($secret): array {
            $record = $this->retireCurrentSecret($record, $secret);
            $record[self::WEBHOOK_SECRET] = $this->secrets->seal($secret);

            return $record;
        });
    }

    public function keyConnectedHere(string $environment, ?string $salesChannelId, string $site): bool
    {
        $stored = $this->record($environment, $salesChannelId)['key_site'] ?? '';

        return \is_string($stored) && $stored !== '' && hash_equals($stored, $site);
    }

    public function keySite(string $environment, ?string $salesChannelId): string
    {
        $stored = $this->record($environment, $salesChannelId)['key_site'] ?? '';

        return \is_string($stored) ? $stored : '';
    }

    public function webhookEndpoint(string $environment, ?string $salesChannelId): string
    {
        $id = $this->record($environment, $salesChannelId)['webhook_endpoint'] ?? '';

        return \is_string($id) ? $id : '';
    }

    public function webhookEndpointHere(string $environment, ?string $salesChannelId, string $url): bool
    {
        $stored = $this->record($environment, $salesChannelId)['webhook_url'] ?? '';

        return \is_string($stored) && $stored !== '' && hash_equals($stored, $url);
    }

    public function saveWebhookEndpoint(string $environment, string $id, string $secret, ?string $scope, string $url): void
    {
        $this->change($environment, $scope, function (array $record) use ($id, $secret, $url): array {
            $record = $this->retireCurrentSecret($record, $secret);
            $record[self::WEBHOOK_SECRET] = $this->secrets->seal(trim($secret));
            $record['webhook_endpoint'] = $id;
            $record['webhook_url'] = $url;

            return $record;
        });
    }

    public function forgetWebhookEndpoint(string $environment, ?string $scope): void
    {
        $this->change($environment, $scope, static function (array $record): array {
            unset(
                $record['webhook_endpoint'],
                $record['webhook_url'],
                $record[self::WEBHOOK_SECRET],
                $record[self::WEBHOOK_SECRET_PREVIOUS],
                $record['webhook_secret_previous_until']
            );

            return $record;
        });
    }

    public function forgetKey(string $environment, ?string $scope): void
    {
        $this->change($environment, $scope, static function (array $record): array {
            unset($record[self::API_KEY], $record['key_source'], $record['connection'], $record['key_site']);

            return $record;
        });
    }

    /**
     * The secrets that verify a webhook: the current one, and the one it replaced for another day.
     *
     * @return list<string>
     */
    public function webhookSecrets(string $environment, ?string $salesChannelId): array
    {
        $secrets = [];
        $current = $this->get($environment, self::WEBHOOK_SECRET, $salesChannelId);
        if ($current !== '') {
            $secrets[] = $current;
        }
        $until = $this->record($environment, $salesChannelId)['webhook_secret_previous_until'] ?? null;
        $previous = $this->get($environment, self::WEBHOOK_SECRET_PREVIOUS, $salesChannelId);
        if ($previous !== '' && \is_int($until) && $until > ($this->now)()) {
            $secrets[] = $previous;
        }

        return $secrets;
    }

    public function previousSecretUntil(string $environment, ?string $salesChannelId): ?int
    {
        $until = $this->record($environment, $salesChannelId)['webhook_secret_previous_until'] ?? null;

        return \is_int($until) ? $until : null;
    }

    public function key(string $environment): string
    {
        if (!Environment::isValid($environment)) {
            throw new \InvalidArgumentException('Unknown Pay.com environment.');
        }

        return self::DOMAIN . '.' . $this->deployment->stack()->name() . '.' . $environment;
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function retireCurrentSecret(array $record, string $replacement): array
    {
        $current = \is_string($record[self::WEBHOOK_SECRET] ?? null) ? trim($this->secrets->open($record[self::WEBHOOK_SECRET])) : '';
        if ($current === '' || hash_equals($current, trim($replacement))) {
            return $record;
        }
        $record[self::WEBHOOK_SECRET_PREVIOUS] = $this->secrets->seal($current);
        $record['webhook_secret_previous_until'] = ($this->now)() + self::REPLACED_SECRET_KEPT_FOR;

        return $record;
    }

    /**
     * The record that applies to a sales channel. Shopware's system config inherits: a sales channel
     * without a record of its own gets all sales channels' record, whose "scope" says so.
     *
     * @return array<string, mixed>
     */
    private function record(string $environment, ?string $salesChannelId): array
    {
        $key = $this->key($environment);
        $memo = $key . '@' . ($salesChannelId ?? '');
        if (!\array_key_exists($memo, $this->memo)) {
            $value = $this->read !== null ? ($this->read)($key, $salesChannelId) : $this->systemConfig->get($key, $salesChannelId);
            $this->memo[$memo] = \is_array($value) ? $value : [];
        }

        return $this->memo[$memo];
    }

    /**
     * This exact scope's own record.
     *
     * @return array<string, mixed>
     */
    private function own(string $environment, ?string $scope): array
    {
        $record = $this->record($environment, $scope);

        return ($record['scope'] ?? null) === $scope ? $record : [];
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $change
     */
    private function change(string $environment, ?string $scope, callable $change): void
    {
        $this->memo = [];
        $record = array_filter($change($this->own($environment, $scope)), static fn ($value): bool => $value !== null && $value !== '');
        unset($record['scope']);
        // What this request read before is stale now.
        $this->memo = [];
        if ($record === []) {
            $this->systemConfig->delete($this->key($environment), $scope);

            return;
        }
        $this->systemConfig->set($this->key($environment), ['scope' => $scope] + $record, $scope);
    }
}
