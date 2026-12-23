<?php

declare(strict_types=1);

namespace PayCom\Shopware\Checkout;

use Doctrine\DBAL\Connection;
use PayCom\Shopware\Config\SecretStore;

/**
 * The Pay.com session a shopper's checkout shows, per Shopware context token (hashed) and slot:
 * "checkout" for the cart, "express" for a product page's own cart, "express_cart" for the cart's
 * express buttons (cart page and off-canvas cart), "order" for an order being paid
 * on the pay page. The storefront and the Store API share it, since both name the shopper by the
 * context token. The client secret and the return token are sealed; rows go after two days.
 */
class CartSessionStore
{
    public const SLOT_CHECKOUT = 'checkout';
    public const SLOT_EXPRESS = 'express';
    public const SLOT_EXPRESS_CART = 'express_cart';
    public const SLOT_ORDER = 'order';
    public const SLOT_SETUP = 'setup';
    /** The payment handler's answer to the confirm page's order placement, until its script reads it. */
    public const SLOT_PLACED = 'placed';

    private const SEALED = ['client_secret', 'clientSecret', 'return_token'];

    public function __construct(private readonly Connection $connection, private readonly SecretStore $secrets)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(string $contextToken, string $slot): ?array
    {
        $raw = $this->connection->fetchOne(
            'SELECT `data` FROM `pay_com_cart_session` WHERE `token_hash` = :token AND `slot` = :slot',
            ['token' => self::hash($contextToken), 'slot' => $slot]
        );
        $data = \is_string($raw) ? json_decode($raw, true) : null;
        if (!\is_array($data)) {
            return null;
        }
        foreach (self::SEALED as $field) {
            if (isset($data[$field]) && \is_string($data[$field])) {
                $data[$field] = $this->secrets->open($data[$field]);
                if ($data[$field] === '') {
                    return null;
                }
            }
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function put(string $contextToken, string $slot, array $data): void
    {
        foreach (self::SEALED as $field) {
            if (isset($data[$field]) && \is_string($data[$field]) && $data[$field] !== '') {
                $data[$field] = $this->secrets->seal($data[$field]);
            }
        }
        $this->connection->executeStatement(
            'INSERT INTO `pay_com_cart_session` (`token_hash`, `slot`, `data`, `updated_at`) VALUES (:token, :slot, :data, :now)
             ON DUPLICATE KEY UPDATE `data` = VALUES(`data`), `updated_at` = VALUES(`updated_at`)',
            [
                'token' => self::hash($contextToken),
                'slot' => $slot,
                'data' => json_encode($data, \JSON_THROW_ON_ERROR),
                'now' => (new \DateTimeImmutable())->format('Y-m-d H:i:s.v'),
            ]
        );
    }

    public function forget(string $contextToken, string $slot): void
    {
        $this->connection->executeStatement(
            'DELETE FROM `pay_com_cart_session` WHERE `token_hash` = :token AND `slot` = :slot',
            ['token' => self::hash($contextToken), 'slot' => $slot]
        );
    }

    /** Shopware moved the shopper to a new context token (a guest signed in): the sessions go along. */
    public function move(string $fromToken, string $toToken): void
    {
        if ($fromToken === $toToken) {
            return;
        }
        $this->connection->executeStatement(
            'DELETE FROM `pay_com_cart_session` WHERE `token_hash` = :to',
            ['to' => self::hash($toToken)]
        );
        $this->connection->executeStatement(
            'UPDATE `pay_com_cart_session` SET `token_hash` = :to WHERE `token_hash` = :from',
            ['to' => self::hash($toToken), 'from' => self::hash($fromToken)]
        );
    }

    public function purge(\DateTimeInterface $before): int
    {
        return (int) $this->connection->executeStatement(
            'DELETE FROM `pay_com_cart_session` WHERE `updated_at` < :before',
            ['before' => $before->format('Y-m-d H:i:s.v')]
        );
    }

    private static function hash(string $contextToken): string
    {
        return hash('sha256', $contextToken);
    }
}
