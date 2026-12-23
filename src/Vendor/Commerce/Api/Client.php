<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Api;

use PayCom\Shopware\Vendor\Commerce\Checkout\ContactDetails;
use PayCom\Shopware\Vendor\Commerce\Checkout\PaymentMethods;
use PayCom\Shopware\Vendor\Commerce\Checkout\SessionLifetime;
use PayCom\Shopware\Vendor\Commerce\Checkout\SessionRelease;
use PayCom\Shopware\Vendor\Commerce\Model\PaymentSession;
use PayCom\Shopware\Vendor\Commerce\Model\SetupSession;
/**
 * The v1 calls the plugins make. Amounts are integer minor units, like the API.
 */
final class Client
{
    private const TIMEOUT_SECONDS = 30;
    /** How often releasePaymentSession() looks, a second apart, whether a payment that runs ends. */
    private const RELEASE_CHECKS = 3;
    /** @var HttpTransport */
    private $transport;
    /** @var string */
    private $apiKey;
    /** @var string */
    private $baseUrl;
    /** @var string */
    private $userAgent;
    /** @var callable(int): mixed */
    private $sleep;
    /**
     * @param string                       $userAgent for example "pay-com-woocommerce/1.0.0 WooCommerce/9.4.0 PHP/8.3.0"
     * @param (callable(int): mixed)|null $sleep     seconds, for tests
     */
    public function __construct(HttpTransport $transport, string $apiKey, string $baseUrl, string $userAgent, ?callable $sleep = null)
    {
        if ($apiKey === '') {
            throw new \InvalidArgumentException('The Pay.com API key is empty.');
        }
        $this->transport = $transport;
        $this->apiKey = $apiKey;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->userAgent = $userAgent;
        $this->sleep = $sleep ?? 'sleep';
    }
    public static function forEnvironment(HttpTransport $transport, string $apiKey, string $environment, string $userAgent): self
    {
        return new self($transport, $apiKey, Environment::baseUrl($environment), $userAgent);
    }
    /**
     * POST /sessions/payment. $params must include customer_reference_id; amount and currency
     * go together. The session lives for a day (SessionLifetime) unless $params has a duration.
     *
     * @param array<string, mixed> $params
     */
    public function createPaymentSession(array $params, string $idempotencyKey): PaymentSession
    {
        return PaymentSession::fromArray($this->requestWithContact('POST', '/sessions/payment', $params + ['duration' => SessionLifetime::MINUTES], $idempotencyKey));
    }
    /**
     * PATCH /sessions/payment/:id. Throws ApiException::isTransactionInFlight() while a payment
     * is being processed. After the session is processed only reference, metadata and
     * description can change.
     *
     * @param array<string, mixed> $params
     */
    public function updatePaymentSession(string $sessionId, array $params): PaymentSession
    {
        return PaymentSession::fromArray($this->requestWithContact('PATCH', '/sessions/payment/' . rawurlencode($sessionId), $params, null));
    }
    /**
     * POST /sessions/payment/:id/refresh. A new client secret for a session that is still open,
     * for example when a shopper comes back to pay an existing order; its lifetime starts again.
     * Throws ApiException once the session is processed or expired, but not when it is blocked.
     */
    public function refreshPaymentSession(string $sessionId): string
    {
        $response = $this->request('POST', '/sessions/payment/' . rawurlencode($sessionId) . '/refresh', ['expiry' => SessionLifetime::MINUTES], null);
        if (!isset($response['client_secret']) || !\is_string($response['client_secret']) || $response['client_secret'] === '') {
            throw new ApiException(200, null, null, 'Pay.com did not return a client secret.');
        }
        return $response['client_secret'];
    }
    public function getPaymentSession(string $sessionId): PaymentSession
    {
        return PaymentSession::fromArray($this->request('GET', '/sessions/payment/' . rawurlencode($sessionId), null, null));
    }
    /**
     * POST /sessions/payment/:id/block. Stops any further payment on a session whose order was
     * cancelled. Throws ApiException::isSessionAlreadyProcessed() if a payment already went
     * through; finalize() then refunds it.
     */
    public function blockPaymentSession(string $sessionId): PaymentSession
    {
        return PaymentSession::fromArray($this->request('POST', '/sessions/payment/' . rawurlencode($sessionId) . '/block', [], null));
    }
    /**
     * Makes sure no new payment can start on a session any more, for example before its order gets
     * another session or is cancelled: blocks it, and says when it took a payment first.
     *
     * Blocking doesn't stop a payment that already started. A card the bank is deciding on is done in
     * seconds, so this waits for it. A payment the shopper left at their bank or wallet may never
     * end, and must not keep them from paying another way: the session counts as released. Should
     * that payment arrive after all, its webhook goes to Finalizer::finalize() with this session's id.
     *
     * @return string one of SessionRelease::*
     * @throws ApiException|TransportException when Pay.com can't say: treat the session as still open
     */
    public function releasePaymentSession(string $sessionId): string
    {
        try {
            return $this->afterBlocking($this->blockPaymentSession($sessionId));
        } catch (ApiException $e) {
            if ($e->isTransactionInFlight()) {
                return SessionRelease::IN_PROGRESS;
            }
            if ($e->httpStatus() === 404) {
                return SessionRelease::RELEASED;
            }
            if (!$e->isSessionAlreadyProcessed()) {
                throw $e;
            }
        }
        // Processed, yet open: a bank payment is waiting for its funds.
        return $this->releaseOf($sessionId, SessionRelease::IN_PROGRESS);
    }
    /** What a session that was just blocked still has running. */
    private function afterBlocking(PaymentSession $session): string
    {
        try {
            // Pay.com refuses the total, even the same one, while a card is being processed.
            $this->updatePaymentSession($session->id, ['amount' => $session->amount, 'currency' => $session->currency]);
            return SessionRelease::RELEASED;
        } catch (ApiException $e) {
            if ($e->httpStatus() !== 400) {
                throw $e;
            }
            if (!$e->isTransactionInFlight()) {
                // Processed just now.
                return $this->releaseOf($session->id, SessionRelease::IN_PROGRESS);
            }
        }
        for ($check = 1; $check <= self::RELEASE_CHECKS; ++$check) {
            ($this->sleep)(1);
            $release = $this->releaseOf($session->id, null);
            if ($release !== null) {
                return $release;
            }
        }
        return SessionRelease::RELEASED;
    }
    /**
     * What a session that was blocked or processed came to; $open for one that still reads open.
     *
     * @template T of string|null
     * @param T $open
     * @return string|T
     */
    private function releaseOf(string $sessionId, ?string $open)
    {
        try {
            $session = $this->getPaymentSession($sessionId);
        } catch (ApiException $e) {
            if ($e->httpStatus() === 404) {
                // Also what a session answers whose payment ended in an error.
                return SessionRelease::RELEASED;
            }
            throw $e;
        }
        if ($session->hasFailed() || $this->awaitsPartialApproval($session)) {
            return SessionRelease::RELEASED;
        }
        return \in_array($session->status, [PaymentSession::STATUS_OPEN, PaymentSession::STATUS_UNKNOWN], \true) ? $open : SessionRelease::COMPLETED;
    }
    /** Part of the amount was approved, and the shopper hasn't said yet whether they take it. */
    public function awaitsPartialApproval(PaymentSession $session): bool
    {
        if ($session->status !== PaymentSession::STATUS_COMPLETED_PARTIALLY || $session->paymentId() === null) {
            return \false;
        }
        $payment = $session->chargeId !== null ? $this->getCharge($session->chargeId) : $this->getHold((string) $session->holdId);
        return \in_array($payment['status'] ?? null, ['requires_authentication', 'requires_confirmation'], \true);
    }
    /**
     * Whether a payment on an open session is being processed (a bank payment waiting for its funds
     * reads "open" for days), without changing the session: Pay.com refuses a new total once one is.
     * For the return page, to tell "we are waiting for your bank" from "you haven't paid yet".
     *
     * It answers for this moment only. An unfinished bank confirmation of a card reads the same until
     * the session ends, so before refusing the shopper another payment ask releasePaymentSession().
     * And no answer tells of a payment made at a wallet's or bank's own site that Pay.com hasn't heard
     * of yet: ask the shopper not to pay again if they just did.
     */
    public function isPaymentInProgress(PaymentSession $session): bool
    {
        if ($session->status !== PaymentSession::STATUS_OPEN) {
            return \false;
        }
        try {
            $this->updatePaymentSession($session->id, ['amount' => $session->amount, 'currency' => $session->currency]);
            return \false;
        } catch (ApiException $e) {
            if ($e->isTransactionInFlight()) {
                return \true;
            }
            if ($e->httpStatus() !== 400) {
                throw $e;
            }
        }
        return $this->getPaymentSession($session->id)->status === PaymentSession::STATUS_OPEN;
    }
    /** @return array<string, mixed> */
    public function getCharge(string $chargeId): array
    {
        return $this->request('GET', '/charges/' . rawurlencode($chargeId), null, null);
    }
    /**
     * POST /charges. With `payment_method` (a saved pm_…), `customer_reference_id` and
     * `off_session: true` this is a merchant-initiated charge, for example a subscription renewal.
     * A decline throws ApiException with chargeId() set.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function createCharge(array $params, string $idempotencyKey): array
    {
        return $this->request('POST', '/charges', ContactDetails::clean($params), $idempotencyKey);
    }
    /**
     * GET /charges/reference/:reference. Throws ApiException: 404 when no charge has it, 400 for an
     * account without unique references (the default), which can't look a charge up this way.
     *
     * @return array<string, mixed>
     */
    public function getChargeByReference(string $reference): array
    {
        return $this->request('GET', '/charges/reference/' . rawurlencode($reference), null, null);
    }
    /** @return array<string, mixed> */
    public function getHold(string $holdId): array
    {
        return $this->request('GET', '/holds/' . rawurlencode($holdId), null, null);
    }
    /**
     * @param int|null $amount minor units; null captures the full hold.
     * @return array<string, mixed>
     */
    public function captureHold(string $holdId, ?int $amount, string $idempotencyKey): array
    {
        $body = $amount === null ? [] : ['amount_to_capture' => $amount];
        return $this->request('POST', '/holds/' . rawurlencode($holdId) . '/capture', $body, $idempotencyKey);
    }
    /** @return array<string, mixed> */
    public function cancelHold(string $holdId, string $idempotencyKey): array
    {
        return $this->request('POST', '/holds/' . rawurlencode($holdId) . '/cancel', [], $idempotencyKey);
    }
    /**
     * POST /refunds. Use PaymentActions::refund(), which can be tried again. The refund's status is
     * "succeeded", or "pending" when it can still fail (refund.failed); a refusal throws.
     *
     * @param int|null $amount minor units; null refunds the full charge.
     * @param array<string, string> $metadata
     * @return array<string, mixed>
     */
    public function createRefund(string $chargeId, ?int $amount, ?string $reference, string $idempotencyKey, array $metadata = []): array
    {
        $body = ['charge' => $chargeId];
        if ($amount !== null) {
            $body['amount_to_refund'] = $amount;
        }
        if ($reference !== null) {
            $body['reference'] = $reference;
        }
        if ($metadata !== []) {
            $body['metadata'] = $metadata;
        }
        return $this->request('POST', '/refunds', $body, $idempotencyKey);
    }
    /** @return array<string, mixed> */
    public function getRefund(string $refundId): array
    {
        return $this->request('GET', '/refunds/' . rawurlencode($refundId), null, null);
    }
    /**
     * POST /sessions/setup: saves a payment method for $params['customer_reference_id'] without
     * charging it.
     *
     * @param array<string, mixed> $params
     */
    public function createSetupSession(array $params, string $idempotencyKey): SetupSession
    {
        return SetupSession::fromArray($this->requestWithContact('POST', '/sessions/setup', $params + ['duration' => SessionLifetime::MINUTES], $idempotencyKey));
    }
    public function getSetupSession(string $sessionId): SetupSession
    {
        return SetupSession::fromArray($this->request('GET', '/sessions/setup/' . rawurlencode($sessionId), null, null));
    }
    /**
     * GET /customers/:reference_id/payment_methods. An empty list when Pay.com has no customer
     * with that reference yet.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listCustomerPaymentMethods(string $customerReferenceId): array
    {
        try {
            $response = $this->request('GET', '/customers/' . rawurlencode($customerReferenceId) . '/payment_methods', null, null);
        } catch (ApiException $e) {
            if ($e->httpStatus() === 404) {
                return [];
            }
            throw $e;
        }
        // The endpoint answers with a bare array; tolerate a {"data": [...]} list too.
        $items = isset($response['data']) && \is_array($response['data']) ? $response['data'] : $response;
        return array_values(array_filter($items, '\is_array'));
    }
    /** @return array<string, mixed> */
    public function getPaymentMethod(string $paymentMethodId): array
    {
        return $this->request('GET', '/payment_methods/' . rawurlencode($paymentMethodId), null, null);
    }
    /** DELETE /payment_methods/:id. Answers 204. */
    public function deletePaymentMethod(string $paymentMethodId, string $idempotencyKey): void
    {
        $this->request('DELETE', '/payment_methods/' . rawurlencode($paymentMethodId), null, $idempotencyKey);
    }
    /**
     * GET /payment_method_domains: the domains Apple Pay (and other wallets that need it) may
     * run on for this account.
     *
     * @return string[]
     */
    public function listPaymentMethodDomains(): array
    {
        $response = $this->request('GET', '/payment_method_domains', null, null);
        $names = isset($response['domain_names']) && \is_array($response['domain_names']) ? $response['domain_names'] : [];
        return array_values(array_map('strval', array_filter($names, '\is_scalar')));
    }
    /**
     * POST /payment_method_domains/register. Pay.com checks that each domain serves
     * /.well-known/apple-developer-merchantid-domain-association; a failed check throws
     * ApiException (400, "Domain check failed") whose details() name each domain and why.
     *
     * @param string[] $domainNames
     */
    public function registerPaymentMethodDomains(array $domainNames, string $idempotencyKey): void
    {
        $this->request('POST', '/payment_method_domains/register', ['domain_names' => array_values($domainNames)], $idempotencyKey);
    }
    /**
     * POST /webhook_endpoints: subscribe a URL to events. Pay.com returns the endpoint's signing
     * secret in this response only.
     *
     * @param string[] $eventTypes
     * @return array{id: string, secret: string}
     */
    public function createWebhookEndpoint(string $url, array $eventTypes, string $name, string $idempotencyKey): array
    {
        $response = $this->request('POST', '/webhook_endpoints', ['url' => $url, 'event_types' => array_values($eventTypes), 'name' => $name], $idempotencyKey);
        $id = isset($response['id']) && \is_string($response['id']) ? $response['id'] : '';
        $secret = isset($response['secret']) && \is_string($response['secret']) ? $response['secret'] : '';
        if ('' === $id || '' === $secret) {
            throw new ApiException(200, null, null, 'Pay.com did not return the webhook endpoint and its secret.');
        }
        return ['id' => $id, 'secret' => $secret];
    }
    /**
     * DELETE /webhook_endpoints/{id}: Pay.com stops sending to it.
     */
    public function deleteWebhookEndpoint(string $webhookEndpointId, string $idempotencyKey): void
    {
        $this->request('DELETE', '/webhook_endpoints/' . rawurlencode($webhookEndpointId), null, $idempotencyKey);
    }
    /**
     * GET /merchants/current/payment_method_options: the account's default payment methods.
     * Also the cheapest call that proves a key works.
     *
     * @return array<string, mixed>
     */
    public function paymentMethodOptions(): array
    {
        return $this->request('GET', '/merchants/current/payment_method_options', null, null);
    }
    /**
     * The payment method types this account's payment sessions offer when the plugin names none:
     * the account defaults' `types` without their `disabled_payment_methods_types`, as the API
     * builds a session, then the types of the default configuration set (GET
     * /configuration_sets/default/payment_methods), which a configuration rule can switch a
     * session to. An account without one, or an API without the endpoint, answers 403 or 404:
     * then only the defaults count. In that order, each type once.
     *
     * A session can offer less (a method without a usable connection is dropped) and adds Apple
     * Pay and Google Pay when the account has them set up, whether or not they are listed here.
     *
     * @return string[]
     */
    public function paymentMethodTypes(): array
    {
        $options = $this->paymentMethodOptions();
        $disabled = self::types($options['disabled_payment_methods_types'] ?? []);
        $types = array_values(array_diff(self::types($options['types'] ?? ['card']), $disabled));
        try {
            $set = $this->request('GET', '/configuration_sets/default/payment_methods', null, null);
        } catch (ApiException $e) {
            if (!\in_array($e->httpStatus(), [403, 404], \true)) {
                throw $e;
            }
            $set = [];
        }
        return array_values(array_unique(array_merge($types, array_diff(self::types($set), $disabled))));
    }
    /**
     * The well-formed method types of a list from the API.
     *
     * @param mixed $list
     * @return string[]
     */
    private static function types($list): array
    {
        if (!\is_array($list)) {
            return [];
        }
        $types = [];
        foreach ($list as $type) {
            if (\is_string($type) && PaymentMethods::isType($type)) {
                $types[] = $type;
            }
        }
        return array_values(array_unique($types));
    }
    /**
     * A request whose billing or shipping details never stop it: they are cleaned, and left out if
     * Pay.com refuses them anyway. A refused request took nothing, so another key is safe.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function requestWithContact(string $method, string $path, array $body, ?string $idempotencyKey): array
    {
        $body = ContactDetails::clean($body);
        try {
            return $this->request($method, $path, $body, $idempotencyKey);
        } catch (ApiException $e) {
            if (!ContactDetails::has($body) || !$e->isAboutContactDetails()) {
                throw $e;
            }
        }
        $body = ContactDetails::without($body);
        return $this->request($method, $path, $body, $idempotencyKey === null ? null : $idempotencyKey . '-no-contact');
    }
    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $body, ?string $idempotencyKey): array
    {
        $headers = [
            'Accept' => 'application/json',
            // Basic auth: the key is the password, and a key for one workspace has no username.
            'authorization' => 'Basic ' . base64_encode(':' . $this->apiKey),
            'User-Agent' => $this->userAgent,
        ];
        $payload = null;
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $payload = json_encode($body === [] ? new \stdClass() : $body, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
            if ($payload === \false) {
                throw new \InvalidArgumentException('Request body could not be encoded as JSON: ' . json_last_error_msg());
            }
        }
        if ($idempotencyKey !== null) {
            $headers['idempotency-key'] = $idempotencyKey;
        }
        $response = $this->transport->send($method, $this->baseUrl . $path, $headers, $payload, self::TIMEOUT_SECONDS);
        if ($response->status < 400 && trim($response->body) === '') {
            // 204 No Content (DELETE).
            return [];
        }
        $decoded = json_decode($response->body, \true);
        if ($response->status >= 400) {
            $error = self::errorOf($decoded);
            throw new ApiException($response->status, isset($error['type']) && \is_scalar($error['type']) ? (string) $error['type'] : null, isset($error['code']) && \is_scalar($error['code']) ? (string) $error['code'] : null, isset($error['message']) && \is_scalar($error['message']) ? (string) $error['message'] : sprintf('Pay.com returned HTTP %d.', $response->status), $error);
        }
        if (!\is_array($decoded)) {
            throw new ApiException($response->status, null, null, 'Pay.com returned a response that is not a JSON object.');
        }
        return $decoded;
    }
    /**
     * {"error": {"type", "code", "message"}}. A repeated answer to an idempotency key can come without
     * the wrapper, or with only a text.
     *
     * @param mixed $decoded
     * @return array<string, mixed>
     */
    private static function errorOf($decoded): array
    {
        if (!\is_array($decoded)) {
            return [];
        }
        $error = $decoded['error'] ?? null;
        if (\is_array($error)) {
            return $error;
        }
        if (\is_string($error) && $error !== '' && !isset($decoded['message'])) {
            return ['message' => $error];
        }
        return isset($decoded['message']) && \is_scalar($decoded['message']) ? $decoded : [];
    }
}
