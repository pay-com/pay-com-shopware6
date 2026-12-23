<?php

declare(strict_types=1);

namespace PayCom\Shopware\Connect;

use Doctrine\DBAL\Connection;
use PayCom\Shopware\Vendor\Commerce\Api\ApiException;
use PayCom\Shopware\Vendor\Commerce\Api\Environment;
use PayCom\Shopware\Vendor\Commerce\Api\HttpTransport;
use PayCom\Shopware\Vendor\Commerce\Api\NoKeyReason;
use PayCom\Shopware\Vendor\Commerce\Api\TransportException;
use PayCom\Shopware\Vendor\Commerce\Connect\ConnectException;
use PayCom\Shopware\Vendor\Commerce\Connect\ConnectRequest;
use PayCom\Shopware\Vendor\Commerce\Connect\PendingConnect;
use PayCom\Shopware\Vendor\Commerce\Webhook\Event;
use PayCom\Shopware\Api\ClientFactory;
use PayCom\Shopware\Api\Transport;
use PayCom\Shopware\Checkout\AccountMethodLists;
use PayCom\Shopware\Config\Credentials;
use PayCom\Shopware\Config\Deployment;
use PayCom\Shopware\Config\SecretStore;
use PayCom\Shopware\Config\Settings;
use PayCom\Shopware\Config\UninstallConfig;
use PayCom\Shopware\Installer\PaymentMethodInstaller;
use PayCom\Shopware\PayDotComPayments;
use PayCom\Shopware\Support\Logger;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Connect with Pay.com (commerce-core's ConnectClient), for all sales channels or
 * one, both environments in one sign-in: PAR with PKCE S256, 2FA (acr urn:pay:acr:2, max_age 300),
 * platform "shopware". The state and verifier stay on the server for 15 minutes, single use, with the
 * admin who started and the stack; the keys arrive server to server and are checked against the
 * stack's API (ConnectClient::complete()).
 *
 * Right after connecting, the shop creates its webhook endpoint with the new key and keeps the signing
 * secret Pay.com returns once. Connect again revokes the replaced key and deletes its endpoint (the
 * replaced secret verifies for another day); Disconnect deletes the endpoint, then revokes the key.
 * A copy of the shop (another APP_URL: a clone, a staging site from a database copy) never revokes
 * the original's key or deletes its endpoint: both record the site they were set up on, and on another
 * site they are only removed locally. Uninstalling the plugin with its data disconnects too.
 *
 * The account's payment methods (AccountMethodLists) are read right after an environment is
 * connected or its key saved, and forgotten when it is disconnected.
 */
class ConnectService
{
    private const PENDING_TTL = 900;

    public function __construct(
        private readonly ClientFactory $clients,
        private readonly Credentials $credentials,
        private readonly Deployment $deployment,
        private readonly CacheItemPoolInterface $cache,
        private readonly Logger $logger,
        private readonly AccountMethodLists $methods,
    ) {
    }

    /**
     * @return string the URL the admin's browser opens to sign in at Pay.com
     */
    public function start(?string $scope, string $adminUserId): string
    {
        if (!$this->deployment->connectAvailable()) {
            throw new ConnectException('unavailable', 'Connecting with Pay.com is not available yet. Enter your API keys instead.');
        }

        try {
            $request = new ConnectRequest('shopware', $this->siteUrl(), $this->returnUrl(), Environment::ALL, PayDotComPayments::VERSION);
        } catch (\InvalidArgumentException) {
            throw new ConnectException('site_mismatch', 'Connecting needs APP_URL to be the shop\'s own address. Enter an API key instead.');
        }
        $pending = $this->clients->connect()->start($request);
        $item = $this->cache->getItem(self::pendingKey($pending->state));
        $item->set(array_merge($pending->toStorage(), [
            'user_id' => $adminUserId,
            'stack' => $this->deployment->stack()->name(),
            'scope' => $scope,
            'expires_at' => time() + self::PENDING_TTL,
        ]));
        $item->expiresAfter(self::PENDING_TTL);
        $this->cache->save($item);

        return $pending->authorizeUrl;
    }

    /**
     * The browser's return from Pay.com (code, state, iss, or error).
     *
     * @param array<string, mixed> $returned
     */
    public function finish(array $returned): Notice
    {
        $state = \is_string($returned['state'] ?? null) ? $returned['state'] : '';
        $item = $state !== '' ? $this->cache->getItem(self::pendingKey($state)) : null;
        $stored = $item !== null && $item->isHit() ? $item->get() : null;
        if ($item !== null) {
            $this->cache->deleteItem($item->getKey());
        }
        if (!\is_array($stored) || (int) ($stored['expires_at'] ?? 0) < time() || !hash_equals((string) ($stored['state'] ?? ''), $state)) {
            return new Notice('error', 'This connect link has expired or was already used. Please connect again.');
        }
        if (($stored['stack'] ?? '') !== $this->deployment->stack()->name()) {
            return new Notice('error', 'The plugin\'s mode changed while connecting. Please connect again.');
        }
        $scope = \is_string($stored['scope'] ?? null) ? $stored['scope'] : null;

        try {
            $connections = $this->clients->connect()->complete(PendingConnect::fromStorage($stored), $returned);
        } catch (ConnectException $e) {
            $this->logger->warning('Connecting to Pay.com did not finish', ['reason' => $e->reason()]);

            return new Notice($e->reason() === 'access_denied' ? 'warning' : 'error', $e->getMessage());
        }

        $site = $this->deployment->siteKey();
        $previousKeys = [];
        $previousEndpoints = [];
        $leftElsewhere = [];
        foreach (array_keys($connections) as $environment) {
            $connected = $this->credentials->hasOwn($environment, $scope) && $this->credentials->keySource($environment, $scope) === Credentials::SOURCE_CONNECT;
            $here = $this->credentials->keyConnectedHere($environment, $scope, $site);
            $previousKeys[$environment] = $connected && $here ? $this->credentials->get($environment, Credentials::API_KEY, $scope) : '';
            if ($connected && !$here) {
                $leftElsewhere[] = self::label($environment);
            }
            $previousEndpoints[$environment] = $this->credentials->hasOwn($environment, $scope)
                && $this->credentials->webhookEndpointHere($environment, $scope, $this->webhookUrl($scope, $environment))
                ? $this->credentials->webhookEndpoint($environment, $scope)
                : '';
        }
        foreach ($connections as $environment => $connection) {
            $this->credentials->saveConnection($environment, $connection, $scope, $site);
        }

        $connected = [];
        $withoutWebhook = [];
        foreach ($connections as $environment => $connection) {
            $webhook = $this->createWebhook($environment, (string) $connection->apiKey, $scope);
            if ($webhook === false) {
                $withoutWebhook[] = self::label($environment);
            }
            if ($webhook === true && $previousEndpoints[$environment] !== '') {
                $this->deleteWebhookQuietly($environment, $previousKeys[$environment], $previousEndpoints[$environment]);
            }
            if ($previousKeys[$environment] !== '' && $previousKeys[$environment] !== $connection->apiKey) {
                $this->revokeQuietly($previousKeys[$environment]);
            }
            $this->logger->info('Connected to Pay.com', ['environment' => $environment, 'scope' => $scope ?? 'all', 'connection_id' => $connection->id]);
            $connected[] = \sprintf('%s: %s', self::label($environment), $connection->merchantName);
            $this->readMethods($environment, $scope);
        }

        $message = \sprintf('Connected to Pay.com. %s.', implode('. ', $connected));
        if ($leftElsewhere !== []) {
            $message .= ' ' . \sprintf('The keys this shop had (%s) were connected on another address, so they were left working there. Revoke them in the Pay.com dashboard if they are no longer used.', implode(', ', $leftElsewhere));
        }
        if ($withoutWebhook !== []) {
            $message .= ' ' . \sprintf('Webhooks for %s could not be set up automatically (the shop needs HTTPS). In the Pay.com dashboard, send events to %s and enter the signing secret here.', implode(', ', $withoutWebhook), $this->webhookUrl($scope, Environment::LIVE));
        }

        return new Notice($withoutWebhook === [] && $leftElsewhere === [] ? 'success' : 'warning', $message);
    }

    public function disconnect(string $environment, ?string $scope): Notice
    {
        if (!Environment::isValid($environment) || !$this->credentials->hasOwn($environment, $scope)) {
            return new Notice('error', 'There is nothing to disconnect here.');
        }
        $source = $this->credentials->keySource($environment, $scope);
        $key = $this->credentials->get($environment, Credentials::API_KEY, $scope);
        $here = $this->credentials->keyConnectedHere($environment, $scope, $this->deployment->siteKey());
        $revoked = $this->leave($environment, $scope);
        if ($this->credentials->webhookEndpoint($environment, $scope) !== '') {
            $this->credentials->forgetWebhookEndpoint($environment, $scope);
        }
        $this->credentials->forgetKey($environment, $scope);
        $this->forgetMethods($environment, $scope);
        if ($source === Credentials::SOURCE_CONNECT && $key !== '' && !$here) {
            return new Notice('warning', \sprintf('%s was removed from this shop. Its key was connected on another address, so it still works there; revoke it in the Pay.com dashboard if it is no longer used.', self::label($environment)));
        }
        if (!$revoked) {
            return new Notice('warning', 'The key was removed from this shop, but Pay.com could not be reached to revoke it. Revoke it in the Pay.com dashboard.');
        }

        return new Notice('success', $source === Credentials::SOURCE_CONNECT
            ? \sprintf('%s disconnected. Its key no longer works.', self::label($environment))
            : 'The API key was removed from this shop. It still works until you delete it in the Pay.com dashboard.');
    }

    /** Every connection of the shop ends at Pay.com, when the plugin is uninstalled with its data. */
    public function disconnectAll(): void
    {
        foreach ($this->methods->scopes(Context::createCLIContext()) as $scope) {
            foreach (Environment::ALL as $environment) {
                if ($this->credentials->hasOwn($environment, $scope)) {
                    $this->leave($environment, $scope);
                }
            }
        }
    }

    /**
     * Made by hand for the uninstall: Shopware has deactivated the plugin by then, its services are
     * gone from the container and its config is hidden from it.
     */
    public static function fromContainer(ContainerInterface $container, HttpTransport $transport = new Transport()): self
    {
        $systemConfig = $container->get(SystemConfigService::class);
        $salesChannels = $container->get('sales_channel.repository');
        $connection = $container->get(Connection::class);
        if (!$systemConfig instanceof SystemConfigService || !$salesChannels instanceof EntityRepository || !$connection instanceof Connection) {
            throw new \LogicException('Shopware\'s system config is missing.');
        }
        $logger = $container->has('logger') ? $container->get('logger') : null;
        $deployment = new Deployment();
        $settings = new Settings($systemConfig);
        $credentials = new Credentials($systemConfig, new SecretStore($deployment), $deployment, null, (new UninstallConfig($connection))->get(...));
        $clients = new ClientFactory($transport, $credentials, $settings, $deployment);
        $log = new Logger($logger instanceof LoggerInterface ? $logger : new NullLogger(), $settings);

        /** @var EntityRepository<SalesChannelCollection> $salesChannels */
        return new self(
            $clients,
            $credentials,
            $deployment,
            new ArrayAdapter(),
            $log,
            new AccountMethodLists($systemConfig, $credentials, $clients, $settings, $deployment, PaymentMethodInstaller::fromContainer($container), $salesChannels, $log)
        );
    }

    /**
     * A key typed in the admin (the fallback to Connect): checked against the stack's API first. It
     * replaces (and revokes) a key Connect made here.
     */
    public function saveManualKey(string $environment, ?string $scope, string $apiKey): Notice
    {
        $apiKey = trim($apiKey);
        if (!Environment::isValid($environment) || $apiKey === '') {
            return new Notice('error', 'Enter an API key.');
        }

        try {
            $this->clients->forKey($apiKey, $environment)->paymentMethodOptions();
        } catch (ApiException|TransportException) {
            return new Notice('error', \sprintf('Pay.com did not accept this key for %s. Check it is a %s key of this account.', self::label($environment), strtolower(self::label($environment))));
        }
        $replaced = $this->credentials->hasOwn($environment, $scope)
            && $this->credentials->keySource($environment, $scope) === Credentials::SOURCE_CONNECT
            && $this->credentials->keyConnectedHere($environment, $scope, $this->deployment->siteKey())
            ? $this->credentials->get($environment, Credentials::API_KEY, $scope)
            : '';
        $this->credentials->saveManualKey($environment, $apiKey, $scope, $this->deployment->siteKey());
        if ($replaced !== '' && $replaced !== $apiKey) {
            $this->revokeQuietly($replaced);
        }
        $this->readMethods($environment, $scope);

        return new Notice('success', \sprintf('The %s API key was saved.', strtolower(self::label($environment))));
    }

    /**
     * What the settings page shows per environment: never a key or secret, only their last four.
     *
     * @return array<string, array<string, mixed>>
     */
    public function status(?string $scope): array
    {
        $site = $this->deployment->siteKey();
        $status = [];
        foreach (Environment::ALL as $environment) {
            $effective = $this->credentials->effectiveScope($environment, $scope);
            $source = $this->credentials->keySource($environment, $scope);
            $connection = $this->credentials->connection($environment, $scope);
            $status[$environment] = [
                'label' => self::label($environment),
                'own' => $this->credentials->hasOwn($environment, $scope),
                'inherited' => $scope !== null && $effective === null && $source !== '',
                'source' => $source,
                'keyHint' => $this->credentials->hint($environment, Credentials::API_KEY, $scope),
                'keyUnreadable' => $this->credentials->unreadable($environment, Credentials::API_KEY, $scope),
                'connectedHere' => $source === '' || $this->credentials->keyConnectedHere($environment, $scope, $site),
                'keySite' => $this->credentials->keySite($environment, $scope),
                'merchant' => \is_array($connection) && \is_array($connection['merchant'] ?? null) ? (string) ($connection['merchant']['name'] ?? '') : '',
                'webhookEndpoint' => $this->credentials->webhookEndpoint($environment, $scope),
                'webhookUrl' => $this->webhookUrl($effective ?? $scope, $environment),
                'webhookSecretHint' => $this->credentials->hint($environment, Credentials::WEBHOOK_SECRET, $scope),
                'previousSecretUntil' => $this->credentials->previousSecretUntil($environment, $scope),
            ];
        }

        return $status;
    }

    public function connectAvailable(): bool
    {
        return $this->deployment->connectAvailable();
    }

    /**
     * What to do when no environment has a key, for the plugin's notices: connect, or where Connect
     * isn't available (login.pay.com can't connect shops yet, so the settings page has no Connect
     * button) enter a key in the settings page's own fields, named as it labels them.
     */
    public function noKeyMessage(): string
    {
        return $this->connectAvailable()
            ? NoKeyReason::message(NoKeyReason::NOT_CONNECTED)
            : 'Enter your Pay.com API key first: on the Sandbox or Live card, open "Enter an API key instead", paste the key into "API key" and click "Check and save the key".';
    }

    public function returnUrl(): string
    {
        return $this->deployment->appUrl() . '/api/pay-com/connect/return';
    }

    public function webhookUrl(?string $scope, string $environment): string
    {
        return $this->deployment->publicUrl() . '/api/pay-com/webhook/' . ($scope ?? 'all') . '/' . $environment;
    }

    public static function label(string $environment): string
    {
        return $environment === Environment::LIVE ? 'Live' : 'Sandbox';
    }

    /**
     * Ends a connection at Pay.com: deletes the webhook endpoint and revokes the key, each only when
     * this very shop made it.
     *
     * @return bool false when the key should have been revoked but couldn't be
     */
    private function leave(string $environment, ?string $scope): bool
    {
        $key = $this->credentials->get($environment, Credentials::API_KEY, $scope);
        $endpoint = $this->credentials->webhookEndpoint($environment, $scope);
        if ($endpoint !== '' && $this->credentials->webhookEndpointHere($environment, $scope, $this->webhookUrl($scope, $environment))) {
            $this->deleteWebhookQuietly($environment, $key, $endpoint);
        }
        if ($key === '' || $this->credentials->keySource($environment, $scope) !== Credentials::SOURCE_CONNECT
            || !$this->credentials->keyConnectedHere($environment, $scope, $this->deployment->siteKey())
        ) {
            return true;
        }

        return $this->revokeQuietly($key);
    }

    private function siteUrl(): string
    {
        return $this->deployment->appUrl() . '/';
    }

    /**
     * @return bool|null true: created; false: couldn't (no HTTPS, refused); null: the merchant manages their own secret
     */
    private function createWebhook(string $environment, string $apiKey, ?string $scope): ?bool
    {
        if ($this->credentials->get($environment, Credentials::WEBHOOK_SECRET, $scope) !== ''
            && $this->credentials->webhookEndpoint($environment, $scope) === ''
        ) {
            return null;
        }
        $url = $this->webhookUrl($scope, $environment);
        if (!str_starts_with($url, 'https://')) {
            $this->logger->warning('No webhook endpoint created: the shop is not on HTTPS', ['environment' => $environment]);

            return false;
        }

        try {
            $endpoint = $this->clients->forKey($apiKey, $environment)->createWebhookEndpoint(
                $url,
                array_merge(Event::ORDER_PAYMENT_TYPES, Event::REFUND_TYPES),
                (string) parse_url($url, \PHP_URL_HOST) . ' (Shopware)',
                'pay-com-' . Uuid::randomHex()
            );
            $this->credentials->saveWebhookEndpoint($environment, (string) $endpoint['id'], (string) $endpoint['secret'], $scope, $url);
        } catch (ApiException|TransportException $e) {
            $this->logger->warning('Could not create the Pay.com webhook endpoint', [
                'environment' => $environment,
                'error' => $e instanceof ApiException ? ($e->errorCode() ?? $e->httpStatus()) : $e->getMessage(),
            ]);

            return false;
        }
        $this->logger->info('Created the Pay.com webhook endpoint', ['environment' => $environment, 'webhook_endpoint_id' => $endpoint['id']]);

        return true;
    }

    private function deleteWebhookQuietly(string $environment, string $apiKey, string $id): bool
    {
        if ($apiKey === '') {
            return false;
        }

        try {
            $this->clients->forKey($apiKey, $environment)->deleteWebhookEndpoint($id, 'pay-com-' . Uuid::randomHex());

            return true;
        } catch (ApiException $e) {
            if ($e->httpStatus() === 404) {
                return true;
            }
            $this->logger->warning('Could not delete a Pay.com webhook endpoint', ['error' => $e->errorCode() ?? $e->httpStatus()]);
        } catch (TransportException $e) {
            $this->logger->warning('Could not delete a Pay.com webhook endpoint', ['error' => $e->getMessage()]);
        }

        return false;
    }

    /** The new key's payment methods. A failure keeps the connection: the daily refresh and Refresh read them later. */
    private function readMethods(string $environment, ?string $scope): void
    {
        try {
            $this->methods->refresh($environment, $scope, Context::createCLIContext());
        } catch (\Throwable $e) {
            $this->logger->warning('Could not read the Pay.com account\'s payment methods after connecting', ['environment' => $environment, 'error' => $e->getMessage()]);
        }
    }

    private function forgetMethods(string $environment, ?string $scope): void
    {
        try {
            $this->methods->forget($environment, $scope, Context::createCLIContext());
        } catch (\Throwable $e) {
            $this->logger->warning('Could not update the Pay.com payment methods after disconnecting', ['environment' => $environment, 'error' => $e->getMessage()]);
        }
    }

    private function revokeQuietly(string $apiKey): bool
    {
        try {
            $this->clients->connect()->revoke($apiKey);

            return true;
        } catch (ConnectException $e) {
            $this->logger->warning('Could not revoke a Pay.com key', ['reason' => $e->reason()]);

            return false;
        }
    }

    private static function pendingKey(string $state): string
    {
        return 'pay_com_connect_' . hash('sha256', $state);
    }
}
