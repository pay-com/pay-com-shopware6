<?php

declare(strict_types=1);

namespace PayCom\Shopware\Order;

use PayCom\Shopware\Vendor\Commerce\Api\ApiException;
use PayCom\Shopware\Vendor\Commerce\Checkout\SessionLifetime;
use PayCom\Shopware\Vendor\Commerce\Finalizer\Outcome;
use PayCom\Shopware\Vendor\Commerce\Model\PaymentSession;
use PayCom\Shopware\Vendor\Commerce\Order\OrderState;
use PayCom\Shopware\Entity\OrderLink\OrderLinkEntity;
use PayCom\Shopware\Support\Logger;
use Shopware\Core\Framework\Context;

/**
 * The safety net for orders nobody came back for:
 *
 * - unpaid orders of the last 2 days, and of the last 14 while a payment is being processed or its
 *   funds are awaited (a bank payment); a renewal whose answer was lost is asked for again;
 * - authorized orders of the last 8 days (an expired hold cancels the payment; one whose order was
 *   cancelled while Pay.com couldn't be reached is released);
 * - failed or cancelled orders of the last 2 days, or 14 with a payment in progress, whose session
 *   paid after all (the Finalizer refunds it, or takes it when the order can be reopened). One whose
 *   session is still open gets it blocked; each is checked until its session is settled.
 *
 * Every order is checked, the one checked longest ago first. A shop with more than fit in one run
 * goes on with the next run.
 */
class Reconciler
{
    private const RUN_SECONDS = 300;

    public function __construct(
        private readonly LinkRepository $links,
        private readonly Settlement $settlement,
        private readonly SessionBlocker $blocker,
        private readonly Renewals $renewals,
        private readonly Payments $payments,
        private readonly OrderReader $orders,
        private readonly Logger $logger,
    ) {
    }

    /**
     * @param (callable(): int)|null $clock Unix time, for tests
     */
    public function run(?callable $clock = null): void
    {
        $clock ??= time(...);
        $context = Context::createCLIContext();
        $inProgress = new \DateTimeImmutable('-14 days');
        $kinds = [
            [fn (OrderLinkEntity $link) => $this->unpaid($link, $context), [PaymentState::PENDING], '-2 days', $inProgress, false],
            [fn (OrderLinkEntity $link) => $this->settlement->settle($link->getOrderId(), 'reconciler', $context), [PaymentState::PROCESSING], '-14 days', null, false],
            [fn (OrderLinkEntity $link) => $this->authorized($link, $context), [PaymentState::AUTHORIZED], '-8 days', null, false],
            [fn (OrderLinkEntity $link) => $this->closed($link, $context), [PaymentState::FAILED, PaymentState::CANCELLED], '-2 days', $inProgress, true],
        ];
        $end = $clock() + self::RUN_SECONDS;
        foreach ($kinds as $i => [$check, $states, $since, $longer, $unsettledOnly]) {
            // Each kind has its share of the time: many unpaid orders never keep the others waiting.
            $until = $clock() + intdiv($end - $clock(), \count($kinds) - $i);
            foreach ($this->links->toCheck($states, new \DateTimeImmutable($since), $longer, $unsettledOnly) as $id) {
                if ($clock() >= $until) {
                    break;
                }
                $this->check($id, $check, $context);
            }
        }
    }

    /**
     * @param callable(OrderLinkEntity): mixed $check
     */
    private function check(string $id, callable $check, Context $context): void
    {
        $link = $this->links->byId($id);
        if ($link === null) {
            return;
        }

        try {
            $check($link);
        } catch (\Throwable $e) {
            $this->logger->warning('Pay.com reconciler could not check an order', ['order_id' => $link->getOrderId(), 'error' => $e->getMessage()]);
        }
        $this->links->save($link->getOrderId(), ['checkedAt' => new \DateTimeImmutable()], $context);
    }

    private function unpaid(OrderLinkEntity $link, Context $context): void
    {
        if (Renewals::isUnanswered($link)) {
            $this->renewals->recover($link->getOrderId(), $context);

            return;
        }
        if ((string) $link->getSessionId() === '' && (string) $link->getRenewalChargeId() === '') {
            return;
        }
        $result = $this->settlement->settle($link->getOrderId(), 'reconciler', $context);
        $started = $link->getPaymentStartedAt()?->getTimestamp() ?? 0;
        if ($result->outcome === Outcome::PENDING && (string) $link->getSessionId() !== ''
            && ($link->getInProgressSince() !== null || $started < time() - SessionLifetime::MINUTES * 60)
        ) {
            // Open after its time to pay ran out: a payment on it is being processed.
            $this->settlement->sessionProgress($link, $context);
        }
    }

    private function authorized(OrderLinkEntity $link, Context $context): void
    {
        $order = $this->orders->find($link->getOrderId(), $context);
        if ($order !== null && OrderGateway::state($order, $link) === OrderState::CANCELLED) {
            $this->payments->void($link->getOrderId(), $context);

            return;
        }
        $this->settlement->settle($link->getOrderId(), 'reconciler', $context);
    }

    private function closed(OrderLinkEntity $link, Context $context): void
    {
        $orderId = $link->getOrderId();
        if ((string) $link->getSessionId() === '' && (string) $link->getRenewalChargeId() !== '' && $link->getPaymentState() === PaymentState::CANCELLED) {
            $this->settlement->settle($orderId, 'reconciler', $context);
        }
        $client = $this->settlement->clientFor($link);
        if ($client !== null && (string) $link->getSessionId() !== '') {
            try {
                $session = $client->getPaymentSession((string) $link->getSessionId());
            } catch (ApiException $e) {
                if ($e->httpStatus() !== 404) {
                    throw $e;
                }
                $session = null;
            }
            if ($session !== null && $session->status === PaymentSession::STATUS_OPEN) {
                // Its block at cancel time didn't go through, or a payment on it is being processed:
                // block it now, check again next run.
                $this->blocker->block($link, $context);

                return;
            }
            if ($session !== null && !$session->hasFailed()) {
                // It paid after all: the Finalizer gives the late payment back, or takes it.
                $this->settlement->settle($orderId, 'reconciler', $context);
            }
        }
        $this->links->save($orderId, ['closedSettledAt' => new \DateTimeImmutable()], $context);
    }
}
