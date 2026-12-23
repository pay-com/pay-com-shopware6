<?php

declare(strict_types=1);

namespace PayCom\Shopware\Payment;

use PayCom\Shopware\Vendor\Commerce\Checkout\PaymentMethods;
use PayCom\Shopware\Vendor\Commerce\Support\LockNotAcquired;
use PayCom\Shopware\Vendor\Commerce\Support\Money;
use PayCom\Shopware\Checkout\Attacher;
use PayCom\Shopware\Checkout\AttachRefused;
use PayCom\Shopware\Checkout\CartSessionStore;
use PayCom\Shopware\Installer\PaymentMethodInstaller;
use PayCom\Shopware\Order\LinkRepository;
use PayCom\Shopware\Order\OrderReader;
use PayCom\Shopware\Order\PaymentActionFailed;
use PayCom\Shopware\Order\Payments;
use PayCom\Shopware\Order\Renewals;
use PayCom\Shopware\Order\Settlement;
use PayCom\Shopware\SavedCards\SavedCards;
use PayCom\Shopware\Support\Logger;
use PayCom\Shopware\Support\TooManySessions;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransactionCaptureRefund\OrderTransactionCaptureRefundCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransactionCaptureRefund\OrderTransactionCaptureRefundEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransactionCaptureRefund\OrderTransactionCaptureRefundStateHandler;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\AbstractPaymentHandler;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\PaymentHandlerType;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Checkout\Payment\Cart\RefundPaymentTransactionStruct;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Checkout\Payment\PaymentMethodCollection;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Struct\Struct;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RouterInterface;

/**
 * Shopware 6.6.10+ and 6.7's payment handler (AbstractPaymentHandler; 6.7 dropped the older
 * asynchronous handler interfaces).
 *
 * Shopware creates the order and its transaction before calling pay(): that is the order-first flow.
 * pay() never charges and never moves the transaction's state (but an order that costs nothing is
 * paid right away). It ties the Pay.com session the
 * shopper's page shows to the order (Attacher), and answers:
 *
 * - the storefront checkout, which placed the order with fetch(): a redirect to a JSON answer for its
 *   script, which then pays on the session in the page;
 * - any other storefront request (Shopware's "complete payment" page, a checkout without script): a
 *   redirect to the plugin's pay page for the order;
 * - the Store API's handle-payment: nothing (a headless storefront attaches through the plugin's own
 *   Store API route).
 *
 * The browser then lands on the plugin's own return URL, where the Finalizer reads the API. Shopware's
 * finalize step isn't used: it would fail or cancel the transaction from the browser's word.
 *
 * Every Pay.com payment method (the card's, each method's own, "Other payment methods") has this
 * handler; PaymentMethodInstaller::typeOfMethod() says which method one pays. Saved cards and
 * subscriptions are the card's. Before Shopware creates an order, validate() refuses one the
 * confirm page's "Submit order" placed while a wallet was picked: a wallet pays with its own button.
 */
class PayComPaymentHandler extends AbstractPaymentHandler
{
    /**
     * The handler's service id, which Shopware stores as the payment method's handler identifier. Not
     * the class name: Shopware lowercases a class name's vendor and short name into
     * `formattedHandlerIdentifier`, which would join "pay" and "com".
     */
    public const IDENTIFIER = 'pay_com_payment_handler';

    /**
     * @param EntityRepository<OrderTransactionCollection> $transactionRepository
     * @param EntityRepository<OrderTransactionCaptureRefundCollection> $refundRepository
     * @param EntityRepository<PaymentMethodCollection> $paymentMethodRepository
     */
    public function __construct(
        private readonly EntityRepository $transactionRepository,
        private readonly OrderReader $orders,
        private readonly Attacher $attacher,
        private readonly CartSessionStore $store,
        private readonly SavedCards $savedCards,
        private readonly Settlement $settlement,
        private readonly Payments $payments,
        private readonly LinkRepository $links,
        private readonly Renewals $renewals,
        private readonly EntityRepository $refundRepository,
        private readonly OrderTransactionCaptureRefundStateHandler $refundStates,
        private readonly RouterInterface $router,
        private readonly Logger $logger,
        private readonly EntityRepository $paymentMethodRepository,
        private readonly RequestStack $requests,
    ) {
    }

    /**
     * Refunds (Shopware's refund API) for every Pay.com payment method; recurring (subscription
     * renewals) only for the card's, which saves the card a renewal charges.
     */
    public function supports(PaymentHandlerType $type, string $paymentMethodId, Context $context): bool
    {
        if ($type === PaymentHandlerType::RECURRING) {
            $method = $this->paymentMethodRepository->search(new Criteria([$paymentMethodId]), $context)->getEntities()->first();

            return PaymentMethodInstaller::typeOfMethod($method) === PaymentMethods::CARD;
        }

        return true;
    }

    /**
     * Before Shopware creates the order. The confirm page hides "Submit order" while a wallet is
     * picked (its own payment method, or its row of the card's list, which the page posts as
     * payComMethod): a wallet's sheet opens only inside the tap on its own button, whose payment
     * places the order with payComWalletButton. An order "Submit order" placed anyway is refused,
     * so it never waits for a payment no button can start. Headless storefronts (the Store API)
     * place orders their own way, and a cart that costs nothing needs no payment at all.
     */
    public function validate(Cart $cart, RequestDataBag $dataBag, SalesChannelContext $context): ?Struct
    {
        $request = $this->requests->getCurrentRequest();
        if ($request === null || self::isStoreApi($request) || $cart->getPrice()->getTotalPrice() <= 0.0) {
            return null;
        }
        $wallet = self::refusedWallet($context->getPaymentMethod(), $dataBag);
        if ($wallet !== null) {
            throw new UseWalletButton(PaymentMethods::name($wallet));
        }

        return null;
    }

    /**
     * The wallet an order placement must be refused for: the picked payment method is a wallet's own,
     * or the card's with a wallet's row of its list picked (payComMethod), and the placement didn't
     * come from that wallet's button (payComWalletButton).
     */
    public static function refusedWallet(?PaymentMethodEntity $picked, RequestDataBag $data): ?string
    {
        $type = PaymentMethodInstaller::typeOfMethod($picked);
        if ($type === PaymentMethods::CARD) {
            $posted = $data->get('payComMethod');
            $type = \is_string($posted) ? $posted : null;
        }

        return $type !== null && PaymentMethods::isWallet($type) && $data->get('payComWalletButton') !== $type ? $type : null;
    }

    /**
     * A subscription's renewal order (Shopware's commercial Subscriptions calls this through
     * PaymentRecurringProcessor): a merchant-initiated charge of the card the subscription's first
     * order saved (Renewals). The first order's session was made to save the card
     * (setup_future_usage off_session, required). An exception makes Shopware mark the payment
     * failed, so there is none while a charge may still go through.
     */
    public function recurring(PaymentTransactionStruct $transaction, Context $context): void
    {
        $orderId = $this->orderId($transaction->getOrderTransactionId(), $context);
        $subscriptionId = $transaction->getRecurring()?->getSubscriptionId();
        $saved = $subscriptionId !== null ? $this->links->savedForSubscription($subscriptionId) : null;
        $order = $orderId !== null ? $this->orders->find($orderId, $context) : null;
        if ($order === null || $subscriptionId === null || $saved === null || (string) $saved->getSavedPaymentMethod() === '') {
            throw PaymentException::recurringInterrupted($transaction->getOrderTransactionId(), 'The subscription has no card saved with Pay.com.');
        }

        try {
            $result = $this->renewals->charge($order, $saved, $transaction->getOrderTransactionId(), $subscriptionId, $context);
        } catch (PaymentActionFailed $e) {
            throw PaymentException::recurringInterrupted($transaction->getOrderTransactionId(), $e->getMessage(), $e);
        } catch (LockNotAcquired) {
            $this->logger->info('Pay.com subscription renewal is being charged already', ['order_id' => $order->getId()]);

            return;
        }
        $this->logger->info('Pay.com subscription renewal', ['order_id' => $order->getId(), 'outcome' => $result->outcome]);
    }

    /**
     * Shopware's own refund API (/api/_action/order_transaction_capture_refund/{id}, which the
     * commercial return management uses): the refund's amount goes back through Pay.com, keyed by
     * the refund's id, and the refund is completed, or in progress while it is pending at the bank
     * (RefundSync completes or fails it then).
     */
    public function refund(RefundPaymentTransactionStruct $transaction, Context $context): void
    {
        $refundId = $transaction->getRefundId();
        $criteria = (new Criteria([$refundId]))->addAssociation('transactionCapture.transaction.order.currency');
        $refund = $this->refundRepository->search($criteria, $context)->getEntities()->first();
        $order = $refund instanceof OrderTransactionCaptureRefundEntity ? $refund->getTransactionCapture()?->getTransaction()?->getOrder() : null;
        if (!$refund instanceof OrderTransactionCaptureRefundEntity || $order === null) {
            throw PaymentException::refundInterrupted($refundId, 'The refund or its order was not found.');
        }

        try {
            $amount = Money::roundToMinorUnits(\sprintf('%.6F', $refund->getAmount()->getTotalPrice()), OrderReader::currency($order));
            $done = $this->payments->refund($order->getId(), $amount, $context, 'shopware', $refundId);
        } catch (PaymentActionFailed $e) {
            if ($e->isUnanswered()) {
                // An exception would make Shopware mark the refund failed, and the merchant start another
                // one. This one stays open: started again, it finds what became of the money.
                $this->links->addNote($order->getId(), \sprintf('Refund %s: %s', $refundId, $e->getMessage()), $context);

                return;
            }

            throw PaymentException::refundInterrupted($refundId, $e->getMessage(), $e);
        }
        // The money moved: the refund follows, whatever else the user's role may edit.
        $context->scope(Context::SYSTEM_SCOPE, function (Context $context) use ($done, $refundId): void {
            $done['pending'] ? $this->refundStates->process($refundId, $context) : $this->refundStates->complete($refundId, $context);
        });
    }

    public function pay(Request $request, PaymentTransactionStruct $transaction, Context $context, ?Struct $validateStruct): ?RedirectResponse
    {
        $orderTransaction = $this->transaction($transaction->getOrderTransactionId(), $context);
        $orderId = $orderTransaction?->getOrderId();
        $salesChannelContext = $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT);
        if ($orderId === null || !$salesChannelContext instanceof SalesChannelContext) {
            return null;
        }
        $order = $this->orders->find($orderId, $context);
        if ($order !== null && OrderReader::amount($order) === 0 && (string) $this->links->forOrder($orderId, $context)?->getSessionId() === '') {
            // A voucher covers the order and nothing was paid for it before: Shopware shows its finish page.
            $this->settlement->settleFree($order, $context);

            return null;
        }
        if (self::isStoreApi($request)) {
            // Headless: POST /store-api/pay-com/attach ties the session to the order.
            return null;
        }
        $subscriptionId = $transaction->getRecurring()?->getSubscriptionId();
        $ajax = $request->headers->get('x-pay-com-checkout') === '1';
        if (!$ajax) {
            return new RedirectResponse($this->router->generate('frontend.pay-com.checkout.pay', ['orderId' => $orderId]));
        }

        // The answer waits for the page's script under the shopper's context token (a payment
        // handler never uses the PHP session: the Store API has none).
        // A saved card is the card's: another method's option never pays one the page posted along.
        $card = PaymentMethodInstaller::typeOfMethod($orderTransaction?->getPaymentMethod()) === PaymentMethods::CARD;
        $this->store->put($salesChannelContext->getToken(), CartSessionStore::SLOT_PLACED, $this->attachForPage($orderId, $request, $salesChannelContext, $subscriptionId, $card));

        return new RedirectResponse($this->router->generate('frontend.pay-com.checkout.placed', ['orderId' => $orderId]));
    }

    /**
     * Only reached through Shopware's finalize-transaction URL, which the plugin never gives a
     * browser. Reads the API; never fails or cancels the transaction on the browser's word.
     */
    public function finalize(Request $request, PaymentTransactionStruct $transaction, Context $context): void
    {
        $orderId = $this->orderId($transaction->getOrderTransactionId(), $context);
        if ($orderId !== null) {
            try {
                $this->settlement->settle($orderId, 'return_url', $context);
            } catch (\Throwable $e) {
                $this->logger->warning('Pay.com finalize from Shopware\'s return failed', ['order_id' => $orderId, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function attachForPage(string $orderId, Request $request, SalesChannelContext $context, ?string $subscriptionId, bool $card): array
    {
        $order = $this->orders->find($orderId, $context->getContext());
        if ($order === null) {
            return ['error' => 'Your order could not be found.', 'snippet' => 'payCom.checkout.failed', 'orderId' => $orderId];
        }

        try {
            $source = null;
            $cardId = $card ? (string) $request->request->get('payComSavedCard', '') : '';
            if ($cardId !== '') {
                $customerId = (string) $context->getCustomer()?->getId();
                $card = $this->savedCards->owned($cardId, $customerId, $this->attacher->environmentKey($order), $context->getContext());
                if ($card === null) {
                    throw AttachRefused::cardGone();
                }
                $source = $card->getPaymentMethodId();
            }

            return $this->attacher->attach(
                $order,
                (string) $request->request->get('payComSessionId', '') ?: null,
                $context,
                CartSessionStore::SLOT_CHECKOUT,
                $source,
                $subscriptionId
            );
        } catch (AttachRefused $e) {
            return ['error' => $e->getMessage(), 'snippet' => $e->snippet, 'orderId' => $orderId] + ($e->isInProgress() ? ['inProgress' => true] : []);
        } catch (TooManySessions $e) {
            return ['error' => $e->getMessage(), 'snippet' => 'payCom.checkout.tooMany', 'orderId' => $orderId];
        } catch (\Throwable $e) {
            $this->logger->error('Pay.com could not attach the session to the order', ['order_id' => $orderId, 'error' => $e->getMessage()]);

            return ['error' => 'The payment could not be started. Please try again.', 'snippet' => 'payCom.checkout.tryAgain', 'orderId' => $orderId];
        }
    }

    private function orderId(string $transactionId, Context $context): ?string
    {
        return $this->transaction($transactionId, $context)?->getOrderId();
    }

    private function transaction(string $transactionId, Context $context): ?OrderTransactionEntity
    {
        $criteria = (new Criteria([$transactionId]))->addAssociation('paymentMethod');
        $transaction = $this->transactionRepository->search($criteria, $context)->getEntities()->first();

        return $transaction instanceof OrderTransactionEntity ? $transaction : null;
    }

    private static function isStoreApi(Request $request): bool
    {
        $scope = $request->attributes->get(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE);
        $scopes = \is_array($scope) ? $scope : (\is_string($scope) ? [$scope] : []);

        return \in_array('store-api', $scopes, true) && !\in_array('storefront', $scopes, true);
    }
}
