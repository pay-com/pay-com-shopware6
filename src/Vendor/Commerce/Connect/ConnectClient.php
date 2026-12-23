<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Connect;

use PayCom\Shopware\Vendor\Commerce\Api\HttpTransport;
use PayCom\Shopware\Vendor\Commerce\Api\Stack;
use PayCom\Shopware\Vendor\Commerce\Api\TransportException;
/**
 * "Connect with Pay.com": the shop gets API keys for the merchant's production workspace and
 * sandbox, approved by a person who signed in to Pay.com with 2FA, without anyone pasting a key.
 *
 * 1. start(): a pushed authorization request (PAR, PKCE S256) for live, sandbox or both. The
 *    browser goes to the URL it returns.
 * 2. The merchant signs in, picks a production workspace and a sandbox, and approves. Pay.com
 *    sends the browser back with a code.
 * 3. complete(): checks state and issuer, exchanges the code with the verifier, and creates the
 *    connections, one per picked workspace. The keys come back in that server-to-server response,
 *    never through the browser, and only for the stack's own APIs.
 */
final class ConnectClient
{
    public const CLIENT_ID = 'pay-com-commerce-plugins';
    public const SCOPE = 'plugin_connection:create';
    public const ACR_TWO_FACTOR = 'urn:pay:acr:2';
    public const MAX_AGE_SECONDS = 300;
    private const TIMEOUT_SECONDS = 20;
    /** @var HttpTransport */
    private $transport;
    /** @var ConnectEndpoints */
    private $endpoints;
    /** @var Stack */
    private $stack;
    /** @var string */
    private $userAgent;
    public function __construct(HttpTransport $transport, ConnectEndpoints $endpoints, Stack $stack, string $userAgent)
    {
        $this->transport = $transport;
        $this->endpoints = $endpoints;
        $this->stack = $stack;
        $this->userAgent = $userAgent;
    }
    public function endpoints(): ConnectEndpoints
    {
        return $this->endpoints;
    }
    public function start(ConnectRequest $request): PendingConnect
    {
        $state = Pkce::state();
        $verifier = Pkce::verifier();
        $details = [['type' => 'pay_com_plugin_connection', 'platform' => $request->platform, 'site_url' => $request->siteUrl, 'environments' => $request->environments, 'plugin_version' => $request->pluginVersion]];
        $response = $this->send('POST', $this->endpoints->parUrl(), ['Content-Type' => 'application/x-www-form-urlencoded'], self::form(['client_id' => self::CLIENT_ID, 'response_type' => 'code', 'redirect_uri' => $request->redirectUri, 'scope' => self::SCOPE, 'state' => $state, 'code_challenge' => Pkce::challenge($verifier), 'code_challenge_method' => 'S256', 'acr_values' => self::ACR_TWO_FACTOR, 'max_age' => (string) self::MAX_AGE_SECONDS, 'authorization_details' => (string) json_encode($details, \JSON_UNESCAPED_SLASHES)]), 'par_failed');
        if (!isset($response['request_uri']) || !\is_string($response['request_uri']) || $response['request_uri'] === '') {
            throw new ConnectException('invalid_response', 'Pay.com sent an unexpected answer. Please try again.');
        }
        $expiresIn = isset($response['expires_in']) && \is_int($response['expires_in']) ? $response['expires_in'] : 60;
        return new PendingConnect($state, $verifier, $request->redirectUri, $request->environments, $this->endpoints->authorizeUrl() . '?' . self::form(['client_id' => self::CLIENT_ID, 'request_uri' => $response['request_uri']]), $expiresIn);
    }
    /**
     * Finish a connect from the query the browser came back with.
     *
     * @param array<string, mixed> $returned code, state, iss, or error
     * @return array<string, Connection> by environment, each with its key; at least one
     */
    public function complete(PendingConnect $pending, array $returned): array
    {
        $state = self::param($returned, 'state');
        if ($state === null || !hash_equals($pending->state, $state)) {
            throw new ConnectException('state_mismatch', 'This connect link has expired or was already used. Please connect again.');
        }
        $error = self::param($returned, 'error');
        if ($error !== null) {
            throw new ConnectException($error === 'access_denied' ? 'access_denied' : 'authorize_error', $error === 'access_denied' ? 'Connecting was cancelled in Pay.com.' : 'Pay.com could not connect the shop. Please try again.');
        }
        // RFC 9207: the code must come from the issuer we sent the merchant to.
        $issuer = self::param($returned, 'iss');
        if ($issuer === null || rtrim($issuer, '/') !== $this->endpoints->issuer()) {
            throw new ConnectException('issuer_mismatch', 'The answer did not come from Pay.com. Please connect again.');
        }
        $code = self::param($returned, 'code');
        if ($code === null) {
            throw new ConnectException('missing_code', 'Pay.com did not finish connecting. Please try again.');
        }
        $token = $this->send('POST', $this->endpoints->tokenUrl(), ['Content-Type' => 'application/x-www-form-urlencoded'], self::form(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $pending->redirectUri, 'client_id' => self::CLIENT_ID, 'code_verifier' => $pending->codeVerifier]), 'token_exchange_failed');
        if (!isset($token['access_token']) || !\is_string($token['access_token']) || $token['access_token'] === '') {
            throw new ConnectException('invalid_response', 'Pay.com sent an unexpected answer. Please try again.');
        }
        $created = $this->send('POST', $this->endpoints->connectionsUrl(), [
            'Authorization' => 'Bearer ' . $token['access_token'],
            'Content-Type' => 'application/json',
            // Pay.com never replays a key: a retry gets 409 and the merchant connects again.
            'idempotency-key' => 'connect-' . hash('sha256', $pending->state),
        ], '{}', 'connection_failed');
        $items = isset($created['connections']) && \is_array($created['connections']) ? $created['connections'] : [];
        try {
            return $this->checkCreated($pending, $items);
        } catch (ConnectException $e) {
            // The shop won't use these keys, so they shouldn't work anywhere.
            $this->revokeAll($items);
            throw $e;
        }
    }
    /**
     * Each connection must be one the shop asked for, at most one per environment, with a key,
     * and on exactly the stack's API for its environment: a key is never sent anywhere else.
     *
     * @param array<mixed> $items
     * @return array<string, Connection>
     */
    private function checkCreated(PendingConnect $pending, array $items): array
    {
        $connections = [];
        foreach ($items as $item) {
            $connection = Connection::fromArray(\is_array($item) ? $item : []);
            if ($connection->apiKey === null || $connection->apiBaseUrl === null) {
                throw new ConnectException('invalid_response', 'Pay.com sent an unexpected answer. Please try again.');
            }
            if (!\in_array($connection->environment, $pending->environments, \true) || isset($connections[$connection->environment])) {
                throw new ConnectException('environment_mismatch', 'Pay.com connected something other than what the shop asked for. Please connect again.');
            }
            if ($connection->apiBaseUrl !== $this->stack->apiBaseUrl($connection->environment)) {
                throw new ConnectException('unexpected_api', 'Pay.com named an API address this plugin doesn\'t expect. Update the plugin and connect again.');
            }
            $connections[$connection->environment] = $connection;
        }
        if ($connections === []) {
            throw new ConnectException('invalid_response', 'Pay.com sent an unexpected answer. Please try again.');
        }
        return $connections;
    }
    /**
     * @param array<mixed> $items
     */
    private function revokeAll(array $items): void
    {
        foreach ($items as $item) {
            if (\is_array($item) && isset($item['api_key']) && \is_string($item['api_key']) && $item['api_key'] !== '') {
                try {
                    $this->revoke($item['api_key']);
                } catch (ConnectException $e) {
                    // Best effort: the merchant can still delete it in the dashboard.
                }
            }
        }
    }
    /** The connection a key belongs to. Also proves the key still works. */
    public function current(string $apiKey): Connection
    {
        return Connection::fromArray($this->send('GET', $this->endpoints->connectionsUrl() . '/current', ['x-paycom-api-key' => $apiKey], null, 'lookup_failed'));
    }
    /** Revoke the key. A key that is already gone counts as revoked. */
    public function revoke(string $apiKey): void
    {
        try {
            $this->send('DELETE', $this->endpoints->connectionsUrl() . '/current', ['x-paycom-api-key' => $apiKey], null, 'revoke_failed');
        } catch (ConnectException $e) {
            if (!$e->isUnauthorized() && $e->httpStatus() !== 404) {
                throw $e;
            }
        }
    }
    /**
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    private function send(string $method, string $url, array $headers, ?string $body, string $reason): array
    {
        $headers['Accept'] = 'application/json';
        $headers['User-Agent'] = $this->userAgent;
        try {
            $response = $this->transport->send($method, $url, $headers, $body, self::TIMEOUT_SECONDS);
        } catch (TransportException $e) {
            throw new ConnectException('unreachable', 'Could not reach Pay.com. Please try again.');
        }
        $decoded = $response->body === '' ? [] : json_decode($response->body, \true);
        if ($response->status >= 400) {
            $code = self::errorCode($decoded) ?? $reason;
            throw new ConnectException($code, self::message($code, $response->status), $response->status);
        }
        if (!\is_array($decoded)) {
            throw new ConnectException('invalid_response', 'Pay.com sent an unexpected answer. Please try again.', $response->status);
        }
        return $decoded;
    }
    /**
     * The most specific code in an error: a problem's reason, then its code (RFC 9457, User
     * Management's /v1 errors), or an OAuth error ({"error": "invalid_grant"}).
     *
     * @param mixed $decoded
     */
    private static function errorCode($decoded): ?string
    {
        if (!\is_array($decoded)) {
            return null;
        }
        foreach (['reason', 'code', 'error'] as $key) {
            if (isset($decoded[$key]) && \is_string($decoded[$key]) && $decoded[$key] !== '') {
                return $decoded[$key];
            }
        }
        return null;
    }
    /** What to tell the merchant. Never Pay.com's own wording, which isn't meant for them. */
    private static function message(string $code, int $status): string
    {
        switch ($code) {
            case 'not_allowed':
                return 'Your Pay.com user can\'t connect shops for this merchant. Ask an Owner or Payments admin, or someone who can edit API keys.';
            case 'network_policy_required':
                return 'Your Pay.com organization only allows API keys limited to certain networks, so the shop can\'t be connected. Create a key in the Pay.com dashboard and enter it here instead.';
            case 'connection_exists':
            case 'conflict':
                return 'This connect was already used. Please connect again.';
            case 'rate_limited':
                return 'Too many attempts. Wait a minute, then try again.';
        }
        if ($status === 429) {
            return 'Too many attempts. Wait a minute, then try again.';
        }
        if ($status === 401 || $status === 403) {
            return 'Pay.com refused the request. Please connect again.';
        }
        return 'Pay.com could not connect the shop. Please try again.';
    }
    /**
     * @param array<string, mixed> $params
     */
    private static function param(array $params, string $key): ?string
    {
        return isset($params[$key]) && \is_string($params[$key]) && $params[$key] !== '' ? $params[$key] : null;
    }
    /**
     * @param array<string, string> $fields
     */
    private static function form(array $fields): string
    {
        return http_build_query($fields, '', '&', \PHP_QUERY_RFC3986);
    }
}
