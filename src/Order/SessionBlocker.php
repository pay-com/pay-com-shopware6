<?php

declare(strict_types=1);

namespace PayCom\Shopware\Order;

use PayCom\Shopware\Vendor\Commerce\Api\ApiException;
use PayCom\Shopware\Vendor\Commerce\Api\TransportException;
use PayCom\Shopware\Vendor\Commerce\Checkout\SessionRelease;
use PayCom\Shopware\Entity\OrderLink\OrderLinkEntity;
use PayCom\Shopware\Support\Logger;
use Shopware\Core\Framework\Context;

/**
 * Blocks an order's session before the order is cancelled or given a new session, so a payment can't
 * complete on it afterwards. While a payment on it is being processed (a bank payment, for days), it
 * can't be blocked: the caller keeps the session on its order then, and that is kept on the order.
 */
class SessionBlocker
{
    /** Nothing was paid on the session, and nothing can be. */
    public const BLOCKED = 'blocked';
    /** A payment is being processed. */
    public const IN_FLIGHT = 'in_flight';
    /** It took a payment: finalize the order. */
    public const PROCESSED = 'processed';
    /** It belongs to another order now. */
    public const MOVED = 'moved';
    /** The shop has no key for its environment any more. */
    public const NO_KEY = 'no_key';
    /** Pay.com didn't say: the session may still be paid. */
    public const UNKNOWN = 'unknown';

    /** @var array<string, true> orders whose session this request already blocked (or chose not to) */
    private array $handled = [];

    public function __construct(
        private readonly Settlement $settlement,
        private readonly LinkRepository $links,
        private readonly Logger $logger,
    ) {
    }

    public function block(OrderLinkEntity $link, ?Context $context = null): string
    {
        $this->handled[$link->getOrderId()] = true;
        $sessionId = (string) $link->getSessionId();
        if ($sessionId === '') {
            return self::BLOCKED;
        }
        $client = $this->settlement->clientFor($link);
        if ($client === null) {
            return self::NO_KEY;
        }

        try {
            $session = $client->getPaymentSession($sessionId);
            if ($session->reference !== $link->getReference() || (string) ($session->metadata['order_id'] ?? '') !== $link->getOrderId()) {
                // The session was moved to another order since: not this order's to block.
                return self::MOVED;
            }
            switch ($client->releasePaymentSession($sessionId)) {
                case SessionRelease::IN_PROGRESS:
                    $this->links->seenInProgress($link, $context);

                    return self::IN_FLIGHT;
                case SessionRelease::COMPLETED:
                    return self::PROCESSED;
                default:
                    return self::BLOCKED;
            }
        } catch (ApiException $e) {
            if ($e->httpStatus() === 404) {
                return self::BLOCKED;
            }
            $this->logger->warning('Could not block a Pay.com session', ['order_id' => $link->getOrderId(), 'error' => $e->errorCode() ?? $e->httpStatus()]);
        } catch (TransportException $e) {
            $this->logger->warning('Could not block a Pay.com session', ['order_id' => $link->getOrderId(), 'error' => $e->getMessage()]);
        }

        return self::UNKNOWN;
    }

    public function skip(string $orderId): void
    {
        $this->handled[$orderId] = true;
    }

    public function handled(string $orderId): bool
    {
        return isset($this->handled[$orderId]);
    }
}
