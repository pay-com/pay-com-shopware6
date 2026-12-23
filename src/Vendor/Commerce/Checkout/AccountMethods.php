<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Checkout;

use PayCom\Shopware\Vendor\Commerce\Api\ApiException;
use PayCom\Shopware\Vendor\Commerce\Api\Client;
use PayCom\Shopware\Vendor\Commerce\Api\Environment;
use PayCom\Shopware\Vendor\Commerce\Api\Stack;
use PayCom\Shopware\Vendor\Commerce\Api\TransportException;
use PayCom\Shopware\Vendor\Commerce\Support\Logger;
use PayCom\Shopware\Vendor\Commerce\Support\NullLogger;
/**
 * Which payment methods the merchant's Pay.com account offers (Client::paymentMethodTypes()),
 * kept per stack and environment so the sandbox's list never stands in for live's.
 *
 * The platform reads it (refresh()) after connecting an environment, after a key is saved, once
 * a day and when the merchant asks; it drops an environment's list (forget()) when that key is
 * disconnected. A failed read keeps the list it had and records why.
 *
 * The list says which payment options exist: a shop gives each method an option of its own
 * (catalog()), and the cart's session still decides, in the browser, which of them show. Every
 * type ever listed stays in catalog() (known()), so an order paid with a method the account has
 * since dropped keeps its option and can still be refunded; offered() says which of them the
 * checkout may show now.
 *
 * The platform owns where the state lives (AccountMethodsStore), the schedule, the Refresh button
 * and the wording; lastError() gives a code for its own translated text.
 */
final class AccountMethods
{
    /** Pay.com refused the key (401, 403). */
    public const ERROR_REFUSED = 'refused';
    /** Pay.com answered with another error status. */
    public const ERROR_STATUS = 'status';
    /** No answer: a timeout, DNS, TLS. */
    public const ERROR_UNREACHABLE = 'unreachable';
    /** @var AccountMethodsStore */
    private $store;
    /** @var Stack */
    private $stack;
    /** @var Logger */
    private $logger;
    /** @var callable(): int */
    private $clock;
    /**
     * @param (callable(): int)|null $clock the time, for tests
     */
    public function __construct(AccountMethodsStore $store, Stack $stack, ?Logger $logger = null, ?callable $clock = null)
    {
        $this->store = $store;
        $this->stack = $stack;
        $this->logger = $logger ?? new NullLogger();
        $this->clock = $clock ?? static function (): int {
            return time();
        };
    }
    /**
     * The account's method types in an environment, in Pay.com's order (the card among them),
     * or null when they were never read.
     *
     * @return string[]|null
     */
    public function types(string $environment): ?array
    {
        $list = $this->state()['lists'][$this->slot($environment)] ?? null;
        if (!\is_array($list) || !isset($list['types']) || !\is_array($list['types'])) {
            return null;
        }
        return array_values(array_filter($list['types'], 'is_string'));
    }
    /** When an environment's list was last read; 0 when never. */
    public function readAt(string $environment): int
    {
        $list = $this->state()['lists'][$this->slot($environment)] ?? null;
        return \is_array($list) && isset($list['at']) && \is_int($list['at']) ? $list['at'] : 0;
    }
    /**
     * Why the last read of an environment's list failed, or null when it didn't: `code` is one
     * of the ERROR_ constants, `status` the HTTP status (0 when there was no answer).
     *
     * @return array{code: string, status: int}|null
     */
    public function lastError(string $environment): ?array
    {
        $error = $this->state()['errors'][$this->slot($environment)] ?? null;
        if (!\is_array($error) || !isset($error['code']) || !\is_string($error['code'])) {
            return null;
        }
        return ['code' => $error['code'], 'status' => isset($error['status']) && \is_int($error['status']) ? $error['status'] : 0];
    }
    /** lastError() in English, for platforms without translations of their own. */
    public function lastErrorMessage(string $environment): ?string
    {
        $error = $this->lastError($environment);
        if ($error === null) {
            return null;
        }
        switch ($error['code']) {
            case self::ERROR_REFUSED:
                return 'Pay.com refused the API key.';
            case self::ERROR_UNREACHABLE:
                return 'Could not reach Pay.com.';
            default:
                return sprintf('Pay.com answered %d.', $error['status']);
        }
    }
    /**
     * Every type any environment's list has had on this shop (in this stack or another).
     *
     * @return string[]
     */
    public function known(): array
    {
        return array_values(array_filter($this->state()['known'], 'is_string'));
    }
    /**
     * Read an environment's list with its key. A failure keeps the list it had.
     *
     * @return bool whether it was read
     */
    public function refresh(string $environment, Client $client): bool
    {
        $slot = $this->slot($environment);
        try {
            $types = $client->paymentMethodTypes();
        } catch (ApiException $e) {
            $refused = \in_array($e->httpStatus(), [401, 403], \true);
            $this->fail($slot, $refused ? self::ERROR_REFUSED : self::ERROR_STATUS, $e->httpStatus(), $environment);
            return \false;
        } catch (TransportException $e) {
            $this->fail($slot, self::ERROR_UNREACHABLE, 0, $environment);
            return \false;
        }
        $state = $this->state();
        $state['lists'][$slot] = ['types' => $types, 'at' => ($this->clock)()];
        unset($state['errors'][$slot]);
        $state['known'] = array_values(array_unique(array_merge($this->known(), $types)));
        $this->store->save($state);
        return \true;
    }
    /** Drop an environment's list, for example when its key is disconnected. Its types stay known. */
    public function forget(string $environment): void
    {
        $state = $this->state();
        $slot = $this->slot($environment);
        unset($state['lists'][$slot], $state['errors'][$slot]);
        $this->store->save($state);
    }
    /**
     * The methods that get a payment option of their own, in checkout order: Apple Pay and
     * Google Pay (a session adds them when the account has them set up, listed or not), then the
     * environment's list, then every type listed before, which keep their option so their orders
     * can still be refunded. Never the card's (the shop's main option) or OTHER.
     *
     * @return string[]
     */
    public function catalog(string $environment): array
    {
        return PaymentMethods::optionTypes(array_merge(PaymentMethods::WALLETS, $this->types($environment) ?? [], $this->known()));
    }
    /**
     * The catalog's methods the checkout may show now: the wallets and the environment's list.
     * Before the list is read, only the wallets.
     *
     * @return string[]
     */
    public function offered(string $environment): array
    {
        return PaymentMethods::optionTypes(array_merge(PaymentMethods::WALLETS, $this->types($environment) ?? []));
    }
    /** Whether a method's option may show now: OTHER, a wallet, or a method of the environment's list. */
    public function isOffered(string $environment, string $type): bool
    {
        return $type === PaymentMethods::OTHER || $type === PaymentMethods::CARD || \in_array($type, $this->offered($environment), \true);
    }
    private function fail(string $slot, string $code, int $status, string $environment): void
    {
        $state = $this->state();
        $state['errors'][$slot] = ['code' => $code, 'status' => $status];
        $this->store->save($state);
        $this->logger->warning('Could not read the Pay.com account\'s payment methods', ['environment' => $environment, 'status' => $status]);
    }
    /** Where an environment's list is kept: per stack (its hosts), so two never mix. */
    private function slot(string $environment): string
    {
        if (!Environment::isValid($environment)) {
            throw new \InvalidArgumentException(sprintf('Unknown environment "%s".', $environment));
        }
        return $this->stack->name() . '_' . $environment;
    }
    /**
     * @return array{lists: array<string, mixed>, errors: array<string, mixed>, known: array<mixed>}
     */
    private function state(): array
    {
        $state = $this->store->load();
        return ['lists' => isset($state['lists']) && \is_array($state['lists']) ? $state['lists'] : [], 'errors' => isset($state['errors']) && \is_array($state['errors']) ? $state['errors'] : [], 'known' => isset($state['known']) && \is_array($state['known']) ? $state['known'] : []];
    }
}
