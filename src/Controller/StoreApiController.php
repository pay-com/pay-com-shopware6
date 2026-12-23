<?php

declare(strict_types=1);

namespace PayCom\Shopware\Controller;

use PayCom\Shopware\Vendor\Commerce\Checkout\PaymentMethods;
use PayCom\Shopware\Vendor\Commerce\Finalizer\Outcome;
use PayCom\Shopware\Vendor\Commerce\Support\Money;
use PayCom\Shopware\Api\MissingKey;
use PayCom\Shopware\Checkout\Attacher;
use PayCom\Shopware\Checkout\AttachRefused;
use PayCom\Shopware\Checkout\CartSessionStore;
use PayCom\Shopware\Checkout\PaymentOptions;
use PayCom\Shopware\Checkout\SessionService;
use PayCom\Shopware\Checkout\SubscriptionCart;
use PayCom\Shopware\Config\Deployment;
use PayCom\Shopware\Config\Settings;
use PayCom\Shopware\Express\ExpressAvailability;
use PayCom\Shopware\Express\ExpressCheckout;
use PayCom\Shopware\Express\ExpressRefused;
use PayCom\Shopware\Express\ExpressRestart;
use PayCom\Shopware\Installer\PaymentMethodInstaller;
use PayCom\Shopware\Order\LinkRepository;
use PayCom\Shopware\Order\OrderReader;
use PayCom\Shopware\Order\Settlement;
use PayCom\Shopware\SavedCards\CustomerCards;
use PayCom\Shopware\SavedCards\SavedCards;
use PayCom\Shopware\Support\Logger;
use PayCom\Shopware\Support\TooManySessions;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Store API routes for headless storefronts (Shopware Frontends, other composable frontends), the
 * same order-first flow and rules as the storefront: the shopper is the Store API's context token
 * (sw-context-token) and sales channel (sw-access-key).
 *
 * 1. POST /store-api/pay-com/session: the cart's session, to mount the SDK on.
 * 2. Shopware's own POST /store-api/checkout/order creates the order (its validation and stock).
 * 3. POST /store-api/pay-com/attach {orderId, sessionId, savedCardId?}: ties the shown session to
 *    the order (or answers with a new one to pay instead, or that it is paid). Shopware's
 *    handle-payment isn't needed: the payment handler does nothing for the Store API.
 * 4. The frontend pays with the SDK and lands on its return page (setting Headless return page) with
 *    ?t=<token>; POST /store-api/pay-com/status {token} finalizes the order from the API and says how
 *    it stands: paid, processing (a bank payment waits for its funds: the shopper is done, never ask
 *    them to pay again), pending (not paid yet), failed, or checking (Pay.com didn't answer).
 *
 * A cart that costs nothing (a voucher covers it) has no session: the session route answers
 * {nothingToPay: true}, and Shopware's handle-payment (or attach) marks its order paid.
 *
 * Pay.com's payment methods: with card fields and "Each payment method is its own option", each
 * method of the merchant's account is a payment method of its own (PaymentMethodInstaller). The
 * session's answer names those the checkout shows (`methods`: id, technical name, type); Shopware's
 * own /store-api/payment-method lists every active one, so a frontend hides the others, and those
 * the session doesn't offer (commerce-checkout: availablePaymentMethods() and offeredOptions()).
 *
 * Saved cards: GET, DELETE, and POST setup + save, for a customer with an account; an order pays
 * with one only on the card's payment method.
 *
 * Express checkout for the cart (Apple Pay and Google Pay outside the checkout, ExpressCheckout):
 * POST /store-api/pay-com/express/start, /quote {address?, shippingOptionId?} and /order {sessionId,
 * payer, shippingOptionId}. An anonymous shopper becomes a guest customer on order: the answer's
 * contextToken (and sw-context-token header) is the new token the frontend keeps using.
 */
#[Route(defaults: ['_routeScope' => ['store-api']])]
class StoreApiController extends AbstractController
{
    public function __construct(
        private readonly CartService $cartService,
        private readonly SessionService $sessions,
        private readonly Attacher $attacher,
        private readonly Settlement $settlement,
        private readonly LinkRepository $links,
        private readonly OrderReader $orders,
        private readonly SavedCards $savedCards,
        private readonly CustomerCards $customerCards,
        private readonly Settings $settings,
        private readonly Deployment $deployment,
        private readonly Logger $logger,
        private readonly ExpressCheckout $express,
        private readonly PaymentOptions $paymentOptions,
    ) {
    }

    #[Route(path: '/store-api/pay-com/express/start', name: 'store-api.pay-com.express.start', methods: ['POST'])]
    public function expressStart(SalesChannelContext $context): JsonResponse
    {
        return $this->expressAnswer(fn (): array => $this->express->start($context, ExpressAvailability::CART, null, true)
            + ['sdkUrl' => $this->deployment->sdkUrl($this->settings->environment($context->getSalesChannelId()))]);
    }

    #[Route(path: '/store-api/pay-com/express/quote', name: 'store-api.pay-com.express.quote', methods: ['POST'])]
    public function expressQuote(Request $request, SalesChannelContext $context): JsonResponse
    {
        $address = $request->request->all()['address'] ?? null;

        return $this->expressAnswer(fn (): array => $this->express->quote(
            $context,
            ExpressAvailability::CART,
            null,
            \is_array($address) ? $address : null,
            (string) $request->request->get('shippingOptionId', '')
        ));
    }

    #[Route(path: '/store-api/pay-com/express/order', name: 'store-api.pay-com.express.order', methods: ['POST'])]
    public function expressOrder(Request $request, SalesChannelContext $context): JsonResponse
    {
        $payer = $request->request->all()['payer'] ?? null;
        $response = $this->expressAnswer(fn (): array => $this->express->placeOrder(
            $context,
            ExpressAvailability::CART,
            null,
            (string) $request->request->get('sessionId', ''),
            \is_array($payer) ? $payer : [],
            (string) $request->request->get('shippingOptionId', '')
        ));
        $answer = json_decode((string) $response->getContent(), true);
        if (\is_array($answer) && \is_string($answer['contextToken'] ?? null)) {
            $response->headers->set(PlatformRequest::HEADER_CONTEXT_TOKEN, $answer['contextToken']);
        }

        return $response;
    }

    #[Route(path: '/store-api/pay-com/session', name: 'store-api.pay-com.session', methods: ['POST'])]
    public function session(SalesChannelContext $context): JsonResponse
    {
        if ($context->getCustomer() === null) {
            return self::error('Sign in or register as a guest first.', Response::HTTP_FORBIDDEN);
        }
        $cart = $this->cartService->getCart($context->getToken(), $context);

        try {
            $amount = Money::roundToMinorUnits(\sprintf('%.6F', max(0.0, $cart->getPrice()->getTotalPrice())), $context->getCurrency()->getIsoCode());
            if ($amount === 0) {
                return self::private(['nothingToPay' => true]);
            }
            $session = $this->sessions->forCart($context, $amount, $context->getCurrency()->getIsoCode(), CartSessionStore::SLOT_CHECKOUT, true, SubscriptionCart::in($cart, $context));
        } catch (TooManySessions $e) {
            return self::error($e->getMessage(), Response::HTTP_TOO_MANY_REQUESTS);
        } catch (MissingKey) {
            return self::error('Pay.com is not available for this sales channel.', Response::HTTP_CONFLICT);
        } catch (\Throwable $e) {
            $this->logger->error('Pay.com could not create a session for a Store API cart', ['error' => $e->getMessage()]);

            return self::error('The payment could not be started.', Response::HTTP_BAD_GATEWAY);
        }

        $salesChannelId = $context->getSalesChannelId();
        $methods = [];
        foreach ($this->paymentOptions->shown($salesChannelId, $context->getContext()) as $id => $type) {
            $methods[] = ['paymentMethodId' => $id, 'technicalName' => PaymentMethodInstaller::technicalName($type), 'type' => $type];
        }

        return self::private($session + [
            'sdkUrl' => $this->deployment->sdkUrl($this->settings->environment($salesChannelId)),
            'paymentForm' => $this->settings->paymentForm($salesChannelId),
            'separateMethods' => $this->settings->separateMethods($salesChannelId),
            'walletsInList' => $this->settings->walletsInList($salesChannelId),
            'methods' => $methods,
            'savedCards' => $this->cardsFor($context),
        ]);
    }

    #[Route(path: '/store-api/pay-com/attach', name: 'store-api.pay-com.attach', methods: ['POST'])]
    public function attach(Request $request, SalesChannelContext $context): JsonResponse
    {
        $orderId = (string) $request->request->get('orderId', '');
        $order = Uuid::isValid($orderId) ? $this->orders->find($orderId, $context->getContext()) : null;
        if ($order === null) {
            return self::error('Unknown order.', Response::HTTP_NOT_FOUND);
        }

        try {
            $source = null;
            $cardId = (string) $request->request->get('savedCardId', '');
            if ($cardId !== '' && PaymentMethodInstaller::typeOfMethod(OrderReader::transaction($order)?->getPaymentMethod()) !== PaymentMethods::CARD) {
                throw new AttachRefused('payCom.checkout.cardGone', 'A saved card pays only with the card\'s payment method.');
            }
            if ($cardId !== '') {
                $card = $this->savedCards->owned($cardId, (string) $context->getCustomer()?->getId(), $this->attacher->environmentKey($order), $context->getContext());
                if ($card === null) {
                    throw AttachRefused::cardGone();
                }
                $source = $card->getPaymentMethodId();
            }
            $answer = $this->attacher->attach($order, (string) $request->request->get('sessionId', '') ?: null, $context, CartSessionStore::SLOT_CHECKOUT, $source, null, true);
        } catch (AttachRefused $e) {
            return self::error($e->getMessage(), $e->isInProgress() ? Response::HTTP_CONFLICT : Response::HTTP_BAD_REQUEST);
        } catch (TooManySessions $e) {
            return self::error($e->getMessage(), Response::HTTP_BAD_REQUEST);
        } catch (\Throwable $e) {
            $this->logger->error('Pay.com could not attach a Store API order', ['order_id' => $orderId, 'error' => $e->getMessage()]);

            return self::error('The payment could not be started.', Response::HTTP_BAD_GATEWAY);
        }

        return self::private($answer);
    }

    /** The headless return page's question: the order's state, from the API. */
    #[Route(path: '/store-api/pay-com/status', name: 'store-api.pay-com.status', methods: ['POST'])]
    public function status(Request $request): JsonResponse
    {
        $link = $this->links->byReturnToken((string) $request->request->get('token', ''));
        if ($link === null) {
            return self::error('Unknown payment.', Response::HTTP_NOT_FOUND);
        }

        try {
            $result = $this->settlement->settle($link->getOrderId(), 'return_url');
            $inProgress = $result->outcome === Outcome::PENDING
                && $this->settlement->sessionProgress($link) === Settlement::SESSION_IN_PROGRESS;
        } catch (\Throwable $e) {
            $this->logger->error('Pay.com finalize from the Store API failed', ['order_id' => $link->getOrderId(), 'error' => $e->getMessage()]);

            return self::private(['orderId' => $link->getOrderId(), 'status' => 'checking']);
        }
        $status = match (true) {
            $inProgress => 'processing',
            Settlement::holdsPayment($result) => 'paid',
            $result->outcome === Outcome::PENDING => 'pending',
            default => 'failed',
        };
        $fresh = $this->links->forOrder($link->getOrderId());

        return self::private(['orderId' => $link->getOrderId(), 'status' => $status, 'paymentState' => $fresh?->getPaymentState()]);
    }

    #[Route(path: '/store-api/pay-com/saved-cards', name: 'store-api.pay-com.saved-cards', defaults: ['_loginRequired' => true], methods: ['GET'])]
    public function savedCards(SalesChannelContext $context): JsonResponse
    {
        return self::private(['cards' => $this->cardsFor($context)]);
    }

    #[Route(path: '/store-api/pay-com/saved-cards/{id}', name: 'store-api.pay-com.saved-cards.delete', defaults: ['_loginRequired' => true], methods: ['DELETE'])]
    public function deleteCard(string $id, SalesChannelContext $context): JsonResponse
    {
        return $this->customerCards->delete($context, $id) ? self::private(['deleted' => true]) : self::error('Unknown card.', Response::HTTP_NOT_FOUND);
    }

    #[Route(path: '/store-api/pay-com/saved-cards/setup', name: 'store-api.pay-com.saved-cards.setup', defaults: ['_loginRequired' => true], methods: ['POST'])]
    public function setup(SalesChannelContext $context): JsonResponse
    {
        try {
            return self::private($this->customerCards->setupSession($context) + ['sdkUrl' => $this->deployment->sdkUrl($this->settings->environment($context->getSalesChannelId()))]);
        } catch (TooManySessions $e) {
            return self::error($e->getMessage(), Response::HTTP_TOO_MANY_REQUESTS);
        } catch (\Throwable $e) {
            $this->logger->error('Pay.com could not start adding a card (Store API)', ['error' => $e->getMessage()]);

            return self::error('The card could not be added.', Response::HTTP_BAD_GATEWAY);
        }
    }

    #[Route(path: '/store-api/pay-com/saved-cards/save', name: 'store-api.pay-com.saved-cards.save', defaults: ['_loginRequired' => true], methods: ['POST'])]
    public function save(Request $request, SalesChannelContext $context): JsonResponse
    {
        return $this->customerCards->save($context, (string) $request->request->get('sessionId', ''))
            ? self::private(['saved' => true, 'cards' => $this->cardsFor($context)])
            : self::error('The card was not saved.', Response::HTTP_BAD_REQUEST);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function cardsFor(SalesChannelContext $context): array
    {
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest() || !$this->settings->savedCards($context->getSalesChannelId())) {
            return [];
        }

        return array_map(static fn ($card): array => $card->toPublic(), $this->customerCards->list($context));
    }

    /**
     * @param \Closure(): array<string, mixed> $handle
     */
    private function expressAnswer(\Closure $handle): JsonResponse
    {
        try {
            return self::private($handle());
        } catch (ExpressRestart $e) {
            return new JsonResponse(['errors' => [['status' => '409', 'detail' => $e->getMessage()]], 'error' => $e->getMessage(), 'restart' => true], Response::HTTP_CONFLICT);
        } catch (ExpressRefused $e) {
            return self::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (TooManySessions $e) {
            return self::error($e->getMessage(), Response::HTTP_TOO_MANY_REQUESTS);
        } catch (MissingKey) {
            return self::error('Pay.com is not available for this sales channel.', Response::HTTP_CONFLICT);
        } catch (\Throwable $e) {
            $this->logger->error('Store API express checkout failed', ['error' => $e->getMessage()]);

            return self::error('Express checkout failed.', Response::HTTP_BAD_GATEWAY);
        }
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function private(array $body): JsonResponse
    {
        $response = new JsonResponse($body);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private static function error(string $message, int $status): JsonResponse
    {
        return new JsonResponse(['errors' => [['status' => (string) $status, 'detail' => $message]], 'error' => $message], $status);
    }
}
