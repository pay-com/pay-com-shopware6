<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Finalizer;

use PayCom\Shopware\Vendor\Commerce\Api\ApiException;
use PayCom\Shopware\Vendor\Commerce\Api\Client;
use PayCom\Shopware\Vendor\Commerce\Api\PaymentActions;
use PayCom\Shopware\Vendor\Commerce\Api\TransportException;
use PayCom\Shopware\Vendor\Commerce\Api\UnknownOutcomeException;
use PayCom\Shopware\Vendor\Commerce\Model\PaymentSession;
use PayCom\Shopware\Vendor\Commerce\Model\SetupSession;
use PayCom\Shopware\Vendor\Commerce\Order\LatePaymentPolicy;
use PayCom\Shopware\Vendor\Commerce\Order\OrderGateway;
use PayCom\Shopware\Vendor\Commerce\Order\OrderSnapshot;
use PayCom\Shopware\Vendor\Commerce\Order\OrderState;
use PayCom\Shopware\Vendor\Commerce\Order\SetupOrderGateway;
use PayCom\Shopware\Vendor\Commerce\Support\Lock;
use PayCom\Shopware\Vendor\Commerce\Support\Logger;
use PayCom\Shopware\Vendor\Commerce\Support\Money;
use PayCom\Shopware\Vendor\Commerce\Support\Redact;
/**
 * The only code that decides whether an order is paid. The return URL, the webhook handler
 * and the reconciler all call finalize(); it is idempotent and serialized per order.
 *
 * It trusts nothing from the browser or the webhook body: it reads the session, charge and
 * hold from the API and checks they belong to this order at this amount.
 *
 * An order paid by a charge the shop created server to server (a merchant-initiated renewal,
 * RenewalCharger) has no session: finalize() then reads that charge, with the same checks. With both
 * (the customer opened the payment page of a renewal), a charge that took money decides first.
 *
 * An order with nothing to pay now whose card the customer saved on a setup session (a free
 * trial) has no payment session either: with a SetupOrderGateway, finalize() reads the setup
 * session and completes the order once the card is saved for the order's customer.
 */
final class Finalizer
{
    private const LOCK_WAIT_SECONDS = 10;
    /** The charge took money, or will when its funds arrive. */
    private const TAKEN = ['succeeded', 'pending', 'succeeded_partially'];
    /** @var Client */
    private $client;
    /** @var OrderGateway */
    private $orders;
    /** @var Lock */
    private $lock;
    /** @var Logger */
    private $logger;
    public function __construct(Client $client, OrderGateway $orders, Lock $lock, Logger $logger)
    {
        $this->client = $client;
        $this->orders = $orders;
        $this->lock = $lock;
        $this->logger = $logger;
    }
    /**
     * @param string      $trigger   return_url, webhook or reconciler, for logs and notes.
     * @param string|null $sessionId the session a webhook is about (Event::paymentSessionId()). When the
     *                               order has moved on to another one, a payment on this one is still
     *                               taken for the order, or given back when it has one already.
     */
    public function finalize(OrderSnapshot $order, string $trigger, ?string $sessionId = null): FinalizeResult
    {
        $hasEarlierSession = $sessionId !== null && $sessionId !== '' && $sessionId !== $order->sessionId;
        if (!self::hasSession($order) && !self::hasCharge($order) && !$this->setsUp($order) && !$hasEarlierSession) {
            return new FinalizeResult(Outcome::NO_SESSION, 'The order has no Pay.com payment session.');
        }
        return $this->lock->synchronized('pay-com-finalize-' . $order->id, self::LOCK_WAIT_SECONDS, function () use ($order, $trigger, $sessionId): FinalizeResult {
            $order = $this->orders->reload($order);
            if ($sessionId !== null && $sessionId !== '' && $sessionId !== $order->sessionId) {
                $result = $this->finalizeEarlierSession($order, $sessionId, $trigger);
                if ($result !== null) {
                    return $result;
                }
            }
            if (!self::hasSession($order)) {
                return !self::hasCharge($order) && $this->setsUp($order) ? $this->finalizeSetup($order, $trigger) : $this->finalizeCharge($order, $trigger);
            }
            if (self::hasCharge($order)) {
                $charge = $this->client->getCharge((string) $order->chargeId);
                if ($this->chargeDecides($order, $charge)) {
                    $result = $this->decideCharge($order, $charge);
                    $this->log($order, $trigger, $result, ['charge_id' => $order->chargeId]);
                    // The session may have taken a payment too, which is then a second one.
                    $again = $this->finalizeEarlierSession($this->orders->reload($order), (string) $order->sessionId, $trigger);
                    return $again !== null && !\in_array($again->outcome, [Outcome::ALREADY_FINAL, Outcome::PENDING, Outcome::FAILED], \true) ? $again : $result;
                }
            }
            return $this->finalizeSession($order, $trigger);
        });
    }
    /**
     * Whether an order with both a server-to-server charge and a session is decided by the charge: it
     * took money that wasn't given back, or the order waits for its funds.
     *
     * @param array<string, mixed> $charge
     */
    private function chargeDecides(OrderSnapshot $order, array $charge): bool
    {
        $chargeId = (string) $order->chargeId;
        return self::awaitsFundsOf($order, $chargeId) || \in_array($charge['status'] ?? null, self::TAKEN, \true) && !\in_array($chargeId, $order->voidedPaymentIds, \true) && self::chargeOwnershipProblem($order, $charge) === null;
    }
    /** Runs inside the lock. */
    private function finalizeSession(OrderSnapshot $order, string $trigger): FinalizeResult
    {
        try {
            $session = $this->client->getPaymentSession((string) $order->sessionId);
        } catch (ApiException $e) {
            if ($e->httpStatus() !== 404) {
                throw $e;
            }
            // Pay.com stops showing a session whose payment ended in an error. A key of another account
            // reads the same, so this is no reason to fail the order.
            return new FinalizeResult(\in_array($order->state, OrderState::SETTLED, \true) ? Outcome::ALREADY_FINAL : Outcome::PENDING, 'Pay.com does not know the payment session.');
        }
        $result = $this->decide($order, $session);
        $this->log($order, $trigger, $result, ['session_id' => $session->id, 'session_status' => $session->status]);
        return $result;
    }
    /**
     * A payment on a session the order doesn't wait for: one it had before (the shopper left a payment
     * unfinished at their bank, came back and got another session), or the session of an order that a
     * server-to-server charge paid. Runs inside the lock.
     *
     * @param bool $endCurrent once this payment is the order's, end the session the order waited for
     * @return FinalizeResult|null null when nothing was paid on it, or it isn't this order's
     */
    private function finalizeEarlierSession(OrderSnapshot $order, string $sessionId, string $trigger, bool $endCurrent = \true): ?FinalizeResult
    {
        try {
            $session = $this->client->getPaymentSession($sessionId);
        } catch (ApiException $e) {
            if ($e->httpStatus() !== 404) {
                throw $e;
            }
            return null;
        }
        $current = $order->sessionId;
        $order->sessionId = $sessionId;
        $problem = $this->ownershipProblem($order, $session);
        if ($session->paymentId() === null || $problem !== null) {
            $order->sessionId = $current;
            if ($session->paymentId() !== null) {
                // Not an error: the webhooks of every shop on the account come here too.
                $this->logger->warning('Pay.com payment on another session does not belong to the order', ['order_id' => $order->id, 'session_id' => $sessionId, 'payment_id' => $session->paymentId(), 'problem' => $problem]);
            }
            return null;
        }
        $result = $this->decide($order, $session);
        $this->log($order, $trigger, $result, ['session_id' => $session->id, 'session_status' => $session->status, 'current_session_id' => $current]);
        if ($endCurrent && $current !== null && $current !== '' && $current !== $sessionId && \in_array($result->outcome, [Outcome::PAID, Outcome::AUTHORIZED, Outcome::PROCESSING, Outcome::NEEDS_REVIEW], \true)) {
            try {
                // The order has its payment: nobody should pay again on the session it waited for.
                $this->client->blockPaymentSession($current);
            } catch (ApiException|TransportException $e) {
                if ($e instanceof ApiException && $e->isSessionAlreadyProcessed()) {
                    // Paid as well: that one is the second payment, and its webhook may never come.
                    $this->finalizeEarlierSession($this->orders->reload($order), $current, $trigger, \false);
                } else {
                    $this->logger->warning('Pay.com session of a paid order could not be blocked', ['order_id' => $order->id, 'session_id' => $current]);
                }
            }
        }
        return $result;
    }
    /** @param array<string, mixed> $context */
    private function log(OrderSnapshot $order, string $trigger, FinalizeResult $result, array $context): void
    {
        $this->logger->info('Pay.com finalize', ['order_id' => $order->id] + $context + ['trigger' => $trigger, 'outcome' => $result->outcome]);
    }
    private static function hasSession(OrderSnapshot $order): bool
    {
        return $order->sessionId !== null && $order->sessionId !== '';
    }
    private static function hasCharge(OrderSnapshot $order): bool
    {
        return $order->chargeId !== null && $order->chargeId !== '';
    }
    /** Whether the order saves a card on a setup session, and the platform completes such orders. */
    private function setsUp(OrderSnapshot $order): bool
    {
        return $order->setupSessionId !== null && $order->setupSessionId !== '' && $this->orders instanceof SetupOrderGateway;
    }
    /** An order with nothing to pay now whose card is saved on a setup session. Runs inside the lock. */
    private function finalizeSetup(OrderSnapshot $order, string $trigger): FinalizeResult
    {
        $session = $this->client->getSetupSession((string) $order->setupSessionId);
        $result = $this->decideSetup($order, $session);
        $this->log($order, $trigger, $result, ['setup_session_id' => $session->id, 'session_status' => $session->status]);
        return $result;
    }
    private function decideSetup(OrderSnapshot $order, SetupSession $session): FinalizeResult
    {
        if ($order->state !== OrderState::PENDING) {
            return new FinalizeResult(Outcome::ALREADY_FINAL, 'The order is already ' . $order->state . '.');
        }
        // Saving a card never pays: only an order that costs nothing now may be completed this way.
        $problem = null;
        if ($order->amount !== 0) {
            $problem = 'A setup session saves a card without paying, but the order costs ' . Money::fromMinorUnits($order->amount, $order->currency) . ' ' . strtoupper($order->currency) . '.';
        } elseif ($order->customerReference === null || $order->customerReference === '' || $session->customerReferenceId === null || !hash_equals($order->customerReference, $session->customerReferenceId)) {
            $problem = 'The setup session belongs to another customer.';
        }
        if ($problem !== null) {
            $this->logger->error('Pay.com setup session does not belong to the order', ['order_id' => $order->id, 'setup_session_id' => $session->id, 'problem' => $problem]);
            return new FinalizeResult(Outcome::REJECTED, $problem);
        }
        if ($session->status === SetupSession::STATUS_FAILED) {
            $reason = Redact::text($session->failureReason ?? 'The card could not be saved.');
            $this->orders->markFailed($order, $reason);
            return new FinalizeResult(Outcome::FAILED, $reason);
        }
        $method = $session->savedPaymentMethod();
        if ($method === null) {
            return new FinalizeResult(Outcome::PENDING, 'The card has not been saved yet.');
        }
        $orders = $this->orders;
        if (!$orders instanceof SetupOrderGateway) {
            return new FinalizeResult(Outcome::NO_SESSION, 'The order has no Pay.com payment session.');
        }
        $orders->markSetUp($order, $session, $method);
        return new FinalizeResult(Outcome::PAID, 'The card was saved; the order has nothing to pay now.');
    }
    /** An order paid by a charge created server to server. Runs inside the lock. */
    private function finalizeCharge(OrderSnapshot $order, string $trigger): FinalizeResult
    {
        if (!self::hasCharge($order)) {
            return new FinalizeResult(Outcome::NO_SESSION, 'The order has no Pay.com payment session.');
        }
        $charge = $this->client->getCharge((string) $order->chargeId);
        $result = $this->decideCharge($order, $charge);
        $this->log($order, $trigger, $result, ['charge_id' => $order->chargeId, 'charge_status' => isset($charge['status']) ? (string) $charge['status'] : '']);
        return $result;
    }
    /**
     * @param array<string, mixed> $charge
     */
    private function decideCharge(OrderSnapshot $order, array $charge): FinalizeResult
    {
        $chargeId = isset($charge['id']) ? (string) $charge['id'] : '';
        $problem = self::chargeOwnershipProblem($order, $charge);
        if ($problem !== null) {
            $this->logger->error('Pay.com charge does not belong to the order', ['order_id' => $order->id, 'charge_id' => $chargeId, 'problem' => $problem]);
            return new FinalizeResult(Outcome::REJECTED, $problem);
        }
        if (\in_array($chargeId, $order->voidedPaymentIds, \true)) {
            return new FinalizeResult(Outcome::VOIDED, 'This payment was already voided.', $chargeId);
        }
        $status = isset($charge['status']) ? (string) $charge['status'] : '';
        if (\in_array($status, ['failed', 'blocked', 'requires_authentication', 'requires_confirmation'], \true)) {
            // Nobody is there to authenticate or confirm a merchant-initiated charge: it failed.
            $reason = $status === 'requires_authentication' ? 'The bank asked the customer to authenticate the payment.' : (isset($charge['failure_message']) && (string) $charge['failure_message'] !== '' ? Redact::text((string) $charge['failure_message']) : 'The charge ' . ($status === 'blocked' ? 'was blocked.' : 'failed.'));
            if ($order->state === OrderState::PENDING || self::awaitsFundsOf($order, $chargeId)) {
                $this->orders->markFailed($order, $reason);
                return new FinalizeResult(Outcome::FAILED, $reason, $chargeId);
            }
            return new FinalizeResult(\in_array($order->state, OrderState::SETTLED, \true) ? Outcome::ALREADY_FINAL : Outcome::FAILED, 'The charge ' . $status . '; the order is ' . $order->state . '.', $chargeId);
        }
        if (!\in_array($status, self::TAKEN, \true)) {
            return new FinalizeResult(Outcome::PENDING, 'Charge status is "' . $status . '".', $chargeId);
        }
        if (self::closedAfterPaying($order, $chargeId)) {
            return new FinalizeResult(Outcome::ALREADY_FINAL, 'The order was paid, then ' . $order->state . '.', $chargeId);
        }
        $held = $this->heldByAPerson($order, $chargeId, $chargeId);
        if ($held !== null) {
            return $held;
        }
        if ($order->state === OrderState::PAID && $order->paymentId === $chargeId) {
            return $this->paidAlready($order, $chargeId, $charge);
        }
        $settledWithOther = \in_array($order->state, OrderState::SETTLED, \true) && $order->paymentId !== $chargeId || self::reviewsAnother($order, [$chargeId]);
        if (\in_array($order->state, OrderState::CLOSED, \true) || $settledWithOther) {
            $late = $this->late($order, null, $chargeId, $settledWithOther);
            if ($late instanceof FinalizeResult) {
                return $late;
            }
            $order = $late;
        }
        $amount = isset($charge['amount']) ? (int) $charge['amount'] : -1;
        $currency = isset($charge['currency']) ? strtolower((string) $charge['currency']) : '';
        // Waiting for its funds, its amount was checked before, or a person accepted it as it is.
        if (!self::awaitsFundsOf($order, $chargeId) && ($amount !== $order->amount || $currency !== $order->currency)) {
            $reason = sprintf('Charged %s %s but the order total is %s %s. Check before fulfilling.', Money::fromMinorUnits(max(0, $amount), $currency !== '' ? $currency : $order->currency), strtoupper($currency), Money::fromMinorUnits($order->amount, $order->currency), strtoupper($order->currency));
            return $this->review($order, $reason, $chargeId);
        }
        return $this->settleChargeStatus($order, null, $chargeId, $charge);
    }
    private function decide(OrderSnapshot $order, PaymentSession $session): FinalizeResult
    {
        $ownershipProblem = $this->ownershipProblem($order, $session);
        if ($ownershipProblem !== null) {
            $this->logger->error('Pay.com session does not belong to the order', ['order_id' => $order->id, 'session_id' => $session->id, 'problem' => $ownershipProblem]);
            return new FinalizeResult(Outcome::REJECTED, $ownershipProblem);
        }
        if ($session->status === PaymentSession::STATUS_OPEN) {
            return \in_array($order->state, [OrderState::PAID, OrderState::AUTHORIZED], \true) ? new FinalizeResult(Outcome::ALREADY_FINAL, 'The order is already ' . $order->state . '.', $order->paymentId) : new FinalizeResult(Outcome::PENDING, 'The payment has not completed yet.');
        }
        if ($session->hasFailed()) {
            // The order's own payment was waiting for its funds, and they didn't come.
            $fundsFailed = $order->state === OrderState::PROCESSING && $order->paymentId !== null && $order->paymentId !== '';
            if ($order->state === OrderState::PENDING || $fundsFailed) {
                $reason = Redact::text($session->failureReason ?? ($session->expiredUnused() ? 'The time to pay ran out.' : 'The payment failed.'));
                $this->orders->markFailed($order, $reason);
                return new FinalizeResult(Outcome::FAILED, $reason);
            }
            return new FinalizeResult(\in_array($order->state, OrderState::SETTLED, \true) ? Outcome::ALREADY_FINAL : Outcome::FAILED, 'The session failed; the order is ' . $order->state . '.');
        }
        $partly = $session->status === PaymentSession::STATUS_COMPLETED_PARTIALLY;
        if ($session->status !== PaymentSession::STATUS_COMPLETED && !$partly) {
            // Between two steps, or waiting for the shopper: nothing is decided yet.
            return new FinalizeResult(Outcome::PENDING, 'Session status is "' . $session->status . '".');
        }
        $paymentId = $session->paymentId();
        if ($paymentId === null) {
            return new FinalizeResult(Outcome::PENDING, 'The session completed but has no charge or hold yet.');
        }
        if (\in_array($paymentId, $order->voidedPaymentIds, \true)) {
            return new FinalizeResult(Outcome::VOIDED, 'This payment was already voided.', $paymentId);
        }
        if ($partly && $this->client->awaitsPartialApproval($session)) {
            return new FinalizeResult(Outcome::PENDING, 'The shopper is asked whether to pay the part that was approved.', $paymentId);
        }
        // A completed payment for an order that was cancelled or failed in the meantime, or a
        // second payment for an order that is already paid: give the money back.
        // A settled order with no recorded payment id was paid some other way (another gateway,
        // or marked paid by hand), so this payment is a duplicate too.
        // The order's own hold, captured: the session may show the capture's charge as well as the
        // hold. That is the same payment, never a second one.
        $sameHold = $session->holdId !== null && $order->paymentId === $session->holdId;
        if (self::closedAfterPaying($order, $sameHold ? (string) $session->holdId : $paymentId)) {
            return new FinalizeResult(Outcome::ALREADY_FINAL, 'The order was paid, then ' . $order->state . '.', $paymentId);
        }
        $held = $this->heldByAPerson($order, $paymentId, $sameHold ? (string) $session->holdId : $paymentId);
        if ($held !== null) {
            return $held;
        }
        $settledWithOther = \in_array($order->state, OrderState::SETTLED, \true) && $order->paymentId !== $paymentId && !$sameHold || self::reviewsAnother($order, [$session->chargeId, $session->holdId]);
        if (\in_array($order->state, OrderState::CLOSED, \true) || $settledWithOther) {
            $late = $this->late($order, $session, $paymentId, $settledWithOther);
            if ($late instanceof FinalizeResult) {
                return $late;
            }
            $order = $late;
        }
        // The order has this payment already: its amount was checked then, or a person accepted it as it
        // is. A total the merchant edited since is not a mismatch.
        $recorded = \in_array($order->state, OrderState::SETTLED, \true) && ($sameHold || $order->paymentId === $paymentId);
        if ($partly && !$recorded) {
            return $this->review($order, self::PARTLY_APPROVED, $paymentId);
        }
        if (!$recorded && ($session->amount !== $order->amount || $session->currency !== $order->currency)) {
            $reason = sprintf('Paid %s %s but the order total is %s %s. Check before fulfilling.', Money::fromMinorUnits($session->amount, $session->currency), strtoupper($session->currency), Money::fromMinorUnits($order->amount, $order->currency), strtoupper($order->currency));
            return $this->review($order, $reason, $paymentId);
        }
        return $session->holdId !== null ? $this->settleHold($order, $session, $session->holdId) : $this->settleCharge($order, $session, (string) $session->chargeId);
    }
    private function settleCharge(OrderSnapshot $order, PaymentSession $session, string $chargeId): FinalizeResult
    {
        $charge = $this->client->getCharge($chargeId);
        if ($order->state === OrderState::PAID && $order->paymentId === $chargeId) {
            return $this->paidAlready($order, $chargeId, $charge);
        }
        return $this->settleChargeStatus($order, $session, $chargeId, $charge);
    }
    /**
     * The amount was checked when the order was paid: a total the merchant edited since is not a
     * mismatch. A dispute opened since puts it on hold; refunds are the platform's to record.
     *
     * @param array<string, mixed> $charge
     */
    private function paidAlready(OrderSnapshot $order, string $chargeId, array $charge): FinalizeResult
    {
        return !empty($charge['disputed']) && $order->reviewPaymentId !== $chargeId ? $this->review($order, self::DISPUTED, $chargeId) : new FinalizeResult(Outcome::ALREADY_FINAL, 'The order is already paid.', $chargeId);
    }
    private const DISPUTED = 'The payment is disputed. Check the dispute in the Pay.com dashboard before fulfilling.';
    private const PARTLY_APPROVED = 'Only part of the amount was approved. Check before fulfilling.';
    /**
     * A charge that must not mark an order paid as it is: disputed, or refunded at Pay.com before the
     * order was confirmed.
     *
     * @param array<string, mixed> $charge
     */
    private static function chargeProblem(array $charge): ?string
    {
        if (!empty($charge['disputed'])) {
            return self::DISPUTED;
        }
        if (!empty($charge['refunded']) || isset($charge['amount_refunded']) && (int) $charge['amount_refunded'] > 0) {
            return 'The payment was refunded at Pay.com before the order was confirmed. Check before fulfilling.';
        }
        return null;
    }
    private function review(OrderSnapshot $order, string $reason, string $paymentId): FinalizeResult
    {
        if ($order->state !== OrderState::ON_HOLD || $order->reviewPaymentId !== $paymentId) {
            $this->orders->markNeedsReview($order, $reason, $paymentId);
        }
        return new FinalizeResult(Outcome::NEEDS_REVIEW, $reason, $paymentId);
    }
    /**
     * @param array<string, mixed> $charge
     */
    private function settleChargeStatus(OrderSnapshot $order, ?PaymentSession $session, string $chargeId, array $charge): FinalizeResult
    {
        $status = isset($charge['status']) ? (string) $charge['status'] : '';
        $problem = \in_array($status, self::TAKEN, \true) ? self::chargeProblem($charge) : null;
        if ($problem !== null) {
            return $this->review($order, $problem, $chargeId);
        }
        switch ($status) {
            case 'succeeded':
                $this->orders->markPaid($order, $chargeId, $session);
                return new FinalizeResult(Outcome::PAID, 'Payment captured.', $chargeId);
            case 'pending':
                if ($order->state === OrderState::PROCESSING && $order->paymentId === $chargeId) {
                    return new FinalizeResult(Outcome::ALREADY_FINAL, 'Still waiting for the funds.', $chargeId);
                }
                $this->orders->markProcessing($order, $chargeId, $session);
                return new FinalizeResult(Outcome::PROCESSING, 'Waiting for the funds to clear.', $chargeId);
            case 'failed':
                if ($order->state === OrderState::PENDING || self::awaitsFundsOf($order, $chargeId)) {
                    $this->orders->markFailed($order, 'The charge failed.');
                }
                return new FinalizeResult(Outcome::FAILED, 'The charge failed.', $chargeId);
            case 'succeeded_partially':
                return $this->review($order, self::PARTLY_APPROVED, $chargeId);
            default:
                return new FinalizeResult(Outcome::PENDING, 'Charge status is "' . $status . '".', $chargeId);
        }
    }
    private function settleHold(OrderSnapshot $order, PaymentSession $session, string $holdId): FinalizeResult
    {
        $hold = $this->client->getHold($holdId);
        $status = isset($hold['status']) ? (string) $hold['status'] : '';
        // An authorization that expired (7 days by default) is cancelled by Pay.com, but its status
        // stays requires_capture: canceled (with canceled_at) tells. A hold someone cancelled says canceled.
        $expired = $status === 'expired' || !empty($hold['canceled']) && \in_array($status, ['requires_capture', ''], \true) || isset($hold['cancellation_reason']) && (string) $hold['cancellation_reason'] === 'hold_on_funds_expired';
        if ($expired) {
            if ($order->state === OrderState::PENDING || $order->state === OrderState::AUTHORIZED) {
                $this->orders->markFailed($order, 'The authorization expired before it was captured.');
            }
            return new FinalizeResult(Outcome::FAILED, 'The authorization expired.', $holdId);
        }
        switch ($status) {
            case 'requires_capture':
                if (\in_array($order->state, [OrderState::AUTHORIZED, OrderState::PAID], \true) && $order->paymentId === $holdId) {
                    return new FinalizeResult(Outcome::ALREADY_FINAL, 'The order is already ' . $order->state . '.', $holdId);
                }
                $this->orders->markAuthorized($order, $holdId, $session);
                return new FinalizeResult(Outcome::AUTHORIZED, 'Funds held; capture on fulfilment.', $holdId);
            case 'succeeded':
                if ($order->state === OrderState::PAID && $order->paymentId === $holdId) {
                    return new FinalizeResult(Outcome::ALREADY_FINAL, 'The order is already paid.', $holdId);
                }
                $captured = self::capturedAmount($hold);
                // The whole of a hold the order has: a person may have accepted it at another amount.
                $wholeHold = $order->state === OrderState::AUTHORIZED && $order->paymentId === $holdId && $captured === $session->amount;
                if ($captured !== null && $captured !== $order->amount && !$wholeHold) {
                    return $this->review($order, sprintf('Captured %s %s but the order total is %s %s. Check before fulfilling.', Money::fromMinorUnits($captured, $session->currency), strtoupper($session->currency), Money::fromMinorUnits($order->amount, $order->currency), strtoupper($order->currency)), $holdId);
                }
                if (self::captureDisputed($hold)) {
                    return $this->review($order, self::DISPUTED, $holdId);
                }
                $this->orders->markPaid($order, $holdId, $session);
                return new FinalizeResult(Outcome::PAID, 'Hold captured.', $holdId);
            case 'canceled':
            case 'failed':
                if ($order->state === OrderState::PENDING || $order->state === OrderState::AUTHORIZED) {
                    $this->orders->markFailed($order, 'The hold was ' . $status . '.');
                }
                return new FinalizeResult(Outcome::FAILED, 'The hold was ' . $status . '.', $holdId);
            default:
                return new FinalizeResult(Outcome::PENDING, 'Hold status is "' . $status . '".', $holdId);
        }
    }
    /** The order was waiting for the funds of this charge. */
    private static function awaitsFundsOf(OrderSnapshot $order, string $chargeId): bool
    {
        return $order->state === OrderState::PROCESSING && $order->paymentId === $chargeId;
    }
    /**
     * What was captured of a hold, in minor units, or null when the API doesn't say.
     *
     * @param array<string, mixed> $hold
     */
    private static function capturedAmount(array $hold): ?int
    {
        $charges = isset($hold['charges']['data']) && \is_array($hold['charges']['data']) ? $hold['charges']['data'] : [];
        $captured = null;
        foreach ($charges as $charge) {
            if (\is_array($charge) && isset($charge['amount']) && \in_array($charge['status'] ?? 'succeeded', ['succeeded', 'pending'], \true)) {
                $captured = ($captured ?? 0) + (int) $charge['amount'];
            }
        }
        return $captured;
    }
    /** @param array<string, mixed> $hold */
    private static function captureDisputed(array $hold): bool
    {
        $charges = isset($hold['charges']['data']) && \is_array($hold['charges']['data']) ? $hold['charges']['data'] : [];
        foreach ($charges as $charge) {
            if (\is_array($charge) && !empty($charge['disputed'])) {
                return \true;
            }
        }
        return \false;
    }
    /**
     * A payment that waits for a person's decision, or whose paid order a person put on hold: never
     * decided again here, or every webhook and reconciler run would undo that.
     *
     * @param string $paymentId  the payment that completed
     * @param string $recordedAs the id the order has it under (a captured hold keeps its hld_…)
     */
    private function heldByAPerson(OrderSnapshot $order, string $paymentId, string $recordedAs): ?FinalizeResult
    {
        $own = $order->paymentId !== null && $order->paymentId === $recordedAs;
        if ($order->state === OrderState::ON_HOLD && $own) {
            return new FinalizeResult(Outcome::ALREADY_FINAL, 'The order has this payment, and is on hold.', $paymentId);
        }
        $reviewed = $order->reviewPaymentId !== null && \in_array($order->reviewPaymentId, [$paymentId, $recordedAs], \true);
        // A pending order was reopened: it takes the payment. An order that has it was accepted.
        if ($reviewed && $order->state !== OrderState::PENDING && !$own) {
            return new FinalizeResult(Outcome::NEEDS_REVIEW, 'This payment waits for a decision.', $paymentId);
        }
        return null;
    }
    /**
     * The order waits for a decision on another payment: this one is a second.
     *
     * @param array<int, string|null> $payments
     */
    private static function reviewsAnother(OrderSnapshot $order, array $payments): bool
    {
        return $order->state === OrderState::ON_HOLD && $order->reviewPaymentId !== null && !\in_array($order->reviewPaymentId, $payments, \true);
    }
    /**
     * The order recorded this very payment, and was cancelled, refunded or failed afterwards (the
     * merchant cancelled or refunded a paid order, an authorization expired). That was decided on
     * purpose: the payment is neither a late one to reopen the order with nor one to refund again.
     */
    private static function closedAfterPaying(OrderSnapshot $order, string $paymentId): bool
    {
        return \in_array($order->state, OrderState::CLOSED, \true) && $order->paymentId !== null && $order->paymentId === $paymentId;
    }
    /**
     * A completed payment for an order that is closed (failed, cancelled, refunded) or already paid
     * with another payment. A failed or cancelled order's own payment goes to the platform's
     * LatePaymentPolicy, when it has one; everything else is given back.
     *
     * @return FinalizeResult|OrderSnapshot the result, or the reopened order to settle.
     */
    private function late(OrderSnapshot $order, ?PaymentSession $session, string $paymentId, bool $settledWithOther)
    {
        $decision = LatePaymentPolicy::VOID;
        if (!$settledWithOther && $this->orders instanceof LatePaymentPolicy && \in_array($order->state, [OrderState::FAILED, OrderState::CANCELLED], \true)) {
            $decision = $this->orders->latePayment($order, $paymentId);
        }
        if ($decision === LatePaymentPolicy::REOPEN) {
            $reopened = $this->orders->reload($order);
            if ($reopened->state === OrderState::PENDING) {
                $this->logger->info('Pay.com late payment reopened the order', ['order_id' => $order->id, 'payment_id' => $paymentId, 'order_state' => $order->state]);
                return $reopened;
            }
            // Said reopened, but isn't: never keep the money silently.
            $decision = LatePaymentPolicy::REVIEW;
        }
        if ($decision === LatePaymentPolicy::REVIEW) {
            $reason = sprintf('Pay.com payment %s completed after the order was %s. Check it, then reopen the order or refund the payment.', $paymentId, $order->state);
            $this->orders->markNeedsReview($order, $reason, $paymentId);
            $this->logger->warning('Pay.com late payment kept for review', ['order_id' => $order->id, 'payment_id' => $paymentId, 'order_state' => $order->state]);
            return new FinalizeResult(Outcome::NEEDS_REVIEW, $reason, $paymentId);
        }
        return $this->void($order, $session, $paymentId);
    }
    private function void(OrderSnapshot $order, ?PaymentSession $session, string $paymentId): FinalizeResult
    {
        $isHold = $session !== null && $session->holdId !== null && $session->chargeId === null;
        $why = \in_array($order->state, OrderState::CLOSED, \true) ? 'the order was already ' . $order->state : 'the order was already paid with ' . ($order->paymentId ?? 'another payment method');
        try {
            $note = $isHold ? $this->cancelHold($paymentId, $why) : $this->refundCharge($order, $paymentId, $why);
        } catch (UnknownOutcomeException $e) {
            return $this->notGivenBack($order, sprintf('Pay.com payment %s must be given back because %s, but Pay.com could not confirm the refund. Check it in the Pay.com dashboard, and refund it there if needed.', $paymentId, $why), $paymentId);
        } catch (ApiException $e) {
            if ($e->isRetryable()) {
                // The next webhook or reconciler run tries again.
                throw $e;
            }
            return $this->notGivenBack($order, sprintf('Pay.com payment %s must be given back because %s, but Pay.com refused: %s Refund it in the Pay.com dashboard.', $paymentId, $why, rtrim(Redact::text($e->getMessage()), '.') . '.'), $paymentId);
        }
        $this->orders->recordVoid($order, $paymentId, $note);
        $this->logger->warning('Pay.com payment voided', ['order_id' => $order->id, 'payment_id' => $paymentId, 'order_state' => $order->state]);
        return new FinalizeResult(Outcome::VOIDED, $note, $paymentId);
    }
    /** A person has to give it back. */
    private function notGivenBack(OrderSnapshot $order, string $reason, string $paymentId): FinalizeResult
    {
        if (!self::reviewsAnother($order, [$paymentId])) {
            return $this->review($order, $reason, $paymentId);
        }
        // The order waits for a decision on its first payment, which must stay the one they decide on.
        $this->orders->recordVoid($order, $paymentId, $reason);
        return new FinalizeResult(Outcome::NEEDS_REVIEW, $reason, $paymentId);
    }
    private function cancelHold(string $holdId, string $why): string
    {
        (new PaymentActions($this->client))->cancel($holdId, 'void-' . $holdId);
        return sprintf('Cancelled Pay.com hold %s because %s.', $holdId, $why);
    }
    /** @throws ApiException when it can't be refunded, unless someone refunded it already */
    private function refundCharge(OrderSnapshot $order, string $chargeId, string $why): string
    {
        try {
            $refund = (new PaymentActions($this->client))->refund($chargeId, null, 'void-' . $order->reference, 'void-' . $chargeId, ['order_id' => $order->id, 'reason' => 'late_or_duplicate_payment']);
        } catch (ApiException $e) {
            if ($e->isRetryable() || empty($this->client->getCharge($chargeId)['refunded'])) {
                throw $e;
            }
            return sprintf('Pay.com charge %s was refunded already; it had to be, because %s.', $chargeId, $why);
        }
        return PaymentActions::isPending($refund) ? sprintf('Refunding Pay.com charge %s because %s. The refund is pending at the bank.', $chargeId, $why) : sprintf('Refunded Pay.com charge %s because %s.', $chargeId, $why);
    }
    /** @param array<string, mixed> $charge */
    private static function chargeOwnershipProblem(OrderSnapshot $order, array $charge): ?string
    {
        if ((string) ($charge['id'] ?? '') !== $order->chargeId) {
            return 'The API returned a different charge than the one on the order.';
        }
        if (!$order->hasReference(isset($charge['reference']) ? (string) $charge['reference'] : null)) {
            return 'The charge reference does not match the order.';
        }
        $problem = $order->metadataProblem(isset($charge['metadata']) && \is_array($charge['metadata']) ? $charge['metadata'] : []);
        return $problem === null ? null : 'The charge ' . $problem;
    }
    private function ownershipProblem(OrderSnapshot $order, PaymentSession $session): ?string
    {
        if ($session->id !== $order->sessionId) {
            return 'The API returned a different session than the one on the order.';
        }
        if (!$order->hasReference($session->reference)) {
            return 'The session reference does not match the order.';
        }
        $problem = $order->metadataProblem($session->metadata);
        return $problem === null ? null : 'The session ' . $problem;
    }
}
