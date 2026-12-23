<?php

declare(strict_types=1);

namespace PayCom\Shopware\SavedCards;

use PayCom\Shopware\Vendor\Commerce\Api\ApiException;
use PayCom\Shopware\Vendor\Commerce\Api\TransportException;
use PayCom\Shopware\Vendor\Commerce\Model\SetupSession;
use PayCom\Shopware\Api\ClientFactory;
use PayCom\Shopware\Checkout\CartSessionStore;
use PayCom\Shopware\Checkout\CustomerReference;
use PayCom\Shopware\Checkout\SessionService;
use PayCom\Shopware\Config\Settings;
use PayCom\Shopware\Entity\SavedCard\SavedCardEntity;
use PayCom\Shopware\Support\Logger;
use PayCom\Shopware\Support\RateLimit;
use Psr\Cache\CacheItemPoolInterface;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * A customer's cards in their account, for the storefront and the Store API alike:
 *
 * - list: the cards of the environment the sales channel pays in, checked with
 *   GET /customers/:reference/payment_methods at most every ten minutes; cards Pay.com no longer has
 *   are dropped here only, and all are kept when the list is empty or the call fails;
 * - add: one setup session (POST /sessions/setup for the customer's own reference, off_session, cards
 *   only), kept with who, which sales channel and which environment it is for, and reused for less
 *   than a day until a card is saved; save() then keeps the card only from that setup session, read from the API, when it
 *   saved a card (not a wallet's) for this customer's reference;
 * - delete: at Pay.com (DELETE /payment_methods/:id) with the key of the environment it was saved
 *   in, and here even when Pay.com refuses (logged, without the pm_).
 */
class CustomerCards
{
    private const SYNC_SECONDS = 600;

    public function __construct(
        private readonly SavedCards $cards,
        private readonly KeepSavedCard $keeper,
        private readonly ClientFactory $clients,
        private readonly CartSessionStore $store,
        private readonly CustomerReference $references,
        private readonly SessionService $sessions,
        private readonly Settings $settings,
        private readonly RateLimit $limit,
        private readonly CacheItemPoolInterface $cache,
        private readonly Logger $logger,
    ) {
    }

    /**
     * @return list<SavedCardEntity>
     */
    public function list(SalesChannelContext $context): array
    {
        $customer = $this->customer($context);
        $environment = $this->environment($context);
        $cards = $this->cards->forCustomer($customer->getId(), $environment, $context->getContext());
        if ($cards === []) {
            return [];
        }
        $item = $this->cache->getItem('pay_com_cards_synced_' . hash('sha256', $customer->getId() . '|' . $environment));
        if ($item->isHit()) {
            return $cards;
        }
        $item->set(time());
        $item->expiresAfter(self::SYNC_SECONDS);
        $this->cache->save($item);

        try {
            $atPayCom = $this->clients->forEnvironment($this->settings->environment($context->getSalesChannelId()), $context->getSalesChannelId())
                ->listCustomerPaymentMethods($this->references->forCustomer($customer, $context->getContext()));
        } catch (ApiException|TransportException|\RuntimeException $e) {
            $this->logger->warning('Could not check saved cards at Pay.com', ['error' => $e->getMessage()]);

            return $cards;
        }
        $known = array_values(array_filter(array_map(static fn (array $method): string => \is_string($method['id'] ?? null) ? $method['id'] : '', $atPayCom)));
        if ($known === []) {
            return $cards;
        }
        $kept = [];
        foreach ($cards as $card) {
            if (\in_array($card->getPaymentMethodId(), $known, true)) {
                $kept[] = $card;
            } else {
                $this->cards->delete($card->getId(), $context->getContext());
            }
        }

        return $kept;
    }

    /**
     * The customer's setup session to add a card on.
     *
     * @return array{sessionId: string, clientSecret: string, sdkUrl?: string}
     */
    public function setupSession(SalesChannelContext $context): array
    {
        $customer = $this->customer($context);
        $environment = $this->environment($context);
        $stored = $this->store->get($context->getToken(), CartSessionStore::SLOT_SETUP);
        if (\is_array($stored) && ($stored['customer_id'] ?? null) === $customer->getId()
            && ($stored['environment'] ?? null) === $environment
            && ($stored['sales_channel_id'] ?? null) === $context->getSalesChannelId()
            && \is_string($stored['client_secret'] ?? null)
            && SessionService::isFresh($stored)
        ) {
            return ['sessionId' => (string) $stored['session_id'], 'clientSecret' => $stored['client_secret']];
        }
        $client = $this->clients->forEnvironment($this->settings->environment($context->getSalesChannelId()), $context->getSalesChannelId());
        $this->limit->hit($customer->getId());
        $session = $client->createSetupSession([
            'customer_reference_id' => $this->references->forCustomer($customer, $context->getContext()),
            'setup_future_usage' => 'off_session',
            'payment_method_types' => ['card'],
            'metadata' => ['source' => 'shopware'],
        ], 'pay-com-' . Uuid::randomHex());
        if ($session->clientSecret === null || $session->clientSecret === '') {
            throw new \RuntimeException('Pay.com did not return a client secret.');
        }
        $this->store->put($context->getToken(), CartSessionStore::SLOT_SETUP, [
            'session_id' => $session->id,
            'client_secret' => $session->clientSecret,
            'customer_id' => $customer->getId(),
            'environment' => $environment,
            'sales_channel_id' => $context->getSalesChannelId(),
            'created_at' => time(),
        ]);

        return ['sessionId' => $session->id, 'clientSecret' => $session->clientSecret];
    }

    /** Keep the card the customer's setup session saved. */
    public function save(SalesChannelContext $context, string $sessionId): bool
    {
        $customer = $this->customer($context);
        $stored = $this->store->get($context->getToken(), CartSessionStore::SLOT_SETUP);
        if (!\is_array($stored) || ($stored['customer_id'] ?? null) !== $customer->getId() || !hash_equals((string) ($stored['session_id'] ?? ''), $sessionId)) {
            return false;
        }
        $reference = $this->references->forCustomer($customer, $context->getContext());
        // With the key of the environment it was made in: the sales channel may have changed since.
        $session = $this->sessions->client($stored)->getSetupSession($sessionId);
        $method = $session->status === SetupSession::STATUS_COMPLETED ? $session->savedPaymentMethod() : null;
        if ($method === null || $method->isWallet() || !$method->isCard()
            || $session->customerReferenceId === null || !hash_equals($reference, $session->customerReferenceId)
        ) {
            return false;
        }
        $this->keeper->keep($customer->getId(), $reference, $method, (string) $stored['environment'], $context->getContext());
        $this->store->forget($context->getToken(), CartSessionStore::SLOT_SETUP);

        return true;
    }

    public function delete(SalesChannelContext $context, string $cardId): bool
    {
        $customer = $this->customer($context);
        $card = $this->cards->owned($cardId, $customer->getId(), $this->environment($context), $context->getContext());
        if ($card === null) {
            return false;
        }
        [, $environment] = array_pad(explode(':', $card->getEnvironment(), 2), 2, '');

        try {
            $this->clients->forEnvironment($environment, $context->getSalesChannelId())->deletePaymentMethod($card->getPaymentMethodId(), 'pay-com-delete-' . $card->getId());
        } catch (ApiException|TransportException|\RuntimeException $e) {
            $this->logger->warning('Pay.com could not delete a saved card; it is deleted in Shopware', ['error' => $e instanceof ApiException ? ($e->errorCode() ?? $e->httpStatus()) : $e->getMessage()]);
        }
        $this->cards->delete($card->getId(), $context->getContext());

        return true;
    }

    private function environment(SalesChannelContext $context): string
    {
        return $this->sessions->environmentKey($this->settings->environment($context->getSalesChannelId()));
    }

    private function customer(SalesChannelContext $context): CustomerEntity
    {
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest()) {
            throw new \InvalidArgumentException('Sign in to manage saved cards.');
        }

        return $customer;
    }
}
