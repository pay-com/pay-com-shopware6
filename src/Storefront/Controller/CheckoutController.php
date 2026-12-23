<?php

declare(strict_types=1);

namespace PayCom\Shopware\Storefront\Controller;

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
use PayCom\Shopware\Installer\PaymentMethodInstaller;
use PayCom\Shopware\Order\LinkRepository;
use PayCom\Shopware\Order\OrderReader;
use PayCom\Shopware\Order\Settlement;
use PayCom\Shopware\Storefront\CheckoutConfig;
use PayCom\Shopware\Support\Logger;
use PayCom\Shopware\Support\TooManySessions;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The storefront's checkout routes: the cart's session for the confirm page's script, the answer to
 * its order placement, the pay page (Shopware's "complete payment", or a checkout without script)
 * and the return URL, where the Finalizer reads the API and decides which page the shopper sees.
 *
 * No CSRF token exists in Shopware's storefront since 6.5 (its session cookie is SameSite=Lax): the
 * JSON routes also want the x-pay-com-checkout header, which no cross-site form can send.
 */
#[Route(defaults: ['_routeScope' => ['storefront']])]
class CheckoutController extends StorefrontController
{
    public function __construct(
        private readonly CartService $cartService,
        private readonly SessionService $sessions,
        private readonly Attacher $attacher,
        private readonly Settlement $settlement,
        private readonly LinkRepository $links,
        private readonly OrderReader $orders,
        private readonly CartSessionStore $store,
        private readonly CheckoutConfig $config,
        private readonly Logger $logger,
        private readonly PaymentOptions $paymentOptions,
    ) {
    }

    #[Route(path: '/pay-com/checkout/session', name: 'frontend.pay-com.checkout.session', defaults: ['XmlHttpRequest' => true], methods: ['POST'])]
    public function session(Request $request, SalesChannelContext $context): JsonResponse
    {
        if ($request->headers->get('x-pay-com-checkout') !== '1') {
            return new JsonResponse(['error' => 'Bad request.'], Response::HTTP_BAD_REQUEST);
        }
        if ($context->getCustomer() === null) {
            return new JsonResponse(['error' => $this->trans('payCom.checkout.signIn')], Response::HTTP_FORBIDDEN);
        }
        $cart = $this->cartService->getCart($context->getToken(), $context);

        try {
            $amount = Money::roundToMinorUnits(\sprintf('%.6F', max(0.0, $cart->getPrice()->getTotalPrice())), $context->getCurrency()->getIsoCode());
            if ($amount === 0) {
                // A voucher covers the cart: Shopware's own "Submit order" places it, and it is paid.
                return self::private(new JsonResponse(['nothingToPay' => true]));
            }
            $session = $this->sessions->forCart($context, $amount, $context->getCurrency()->getIsoCode(), mustSave: SubscriptionCart::in($cart, $context));
        } catch (TooManySessions) {
            return new JsonResponse(['error' => $this->trans('payCom.checkout.tooMany')], Response::HTTP_TOO_MANY_REQUESTS);
        } catch (MissingKey) {
            return new JsonResponse(['error' => $this->trans('payCom.checkout.unavailable')], Response::HTTP_CONFLICT);
        } catch (\Throwable $e) {
            $this->logger->error('Pay.com could not create a session for the cart', ['error' => $e->getMessage()]);

            return new JsonResponse(['error' => $this->trans('payCom.checkout.unavailable')], Response::HTTP_BAD_GATEWAY);
        }

        return self::private(new JsonResponse($session + ['sdkUrl' => $this->config->sdkUrl($context->getSalesChannelId())]));
    }

    /** The payment handler's answer to the confirm page's order placement (see PayComPaymentHandler::pay()). */
    #[Route(path: '/pay-com/checkout/placed/{orderId}', name: 'frontend.pay-com.checkout.placed', defaults: ['XmlHttpRequest' => true], methods: ['GET'])]
    public function placed(string $orderId, Request $request, SalesChannelContext $context): JsonResponse
    {
        $result = $this->store->get($context->getToken(), CartSessionStore::SLOT_PLACED);
        if (!\is_array($result) || ($result['orderId'] ?? null) !== $orderId) {
            return new JsonResponse(['error' => $this->trans('payCom.checkout.failed')], Response::HTTP_NOT_FOUND);
        }
        $this->store->forget($context->getToken(), CartSessionStore::SLOT_PLACED);
        $result['retryUrl'] = $this->generateUrl('frontend.account.edit-order.page', ['orderId' => $orderId]);
        if (\is_string($result['snippet'] ?? null)) {
            $result['error'] = $this->trans($result['snippet']);
            unset($result['snippet']);
        }
        if (!empty($result['inProgress'])) {
            $this->addFlash(self::INFO, $result['error']);
        }
        if (!empty($result['paid']) || !empty($result['inProgress'])) {
            $result['redirect'] = $this->generateUrl('frontend.checkout.finish.page', ['orderId' => $orderId]);
        }
        if (isset($result['remount']) || isset($result['ready'])) {
            $result['sdkUrl'] = $this->config->sdkUrl($context->getSalesChannelId());
        }

        return self::private(new JsonResponse($result));
    }

    /**
     * Pay an existing order: Shopware's "complete payment" page sends the shopper here, as does a
     * checkout whose script didn't run.
     */
    #[Route(path: '/pay-com/checkout/pay/{orderId}', name: 'frontend.pay-com.checkout.pay', methods: ['GET'])]
    public function pay(string $orderId, SalesChannelContext $context): Response
    {
        $order = $this->orders->find($orderId, $context->getContext());
        if ($order === null || $context->getCustomer() === null) {
            return $this->redirectToRoute('frontend.account.order.page');
        }

        try {
            $answer = $this->attacher->forPayPage($order, $context);
        } catch (AttachRefused $e) {
            if ($e->isInProgress()) {
                $this->addFlash(self::INFO, $this->trans($e->snippet));

                return $this->redirectToRoute('frontend.checkout.finish.page', ['orderId' => $orderId]);
            }
            $this->addFlash(self::DANGER, $this->trans($e->snippet));

            return $this->redirectToRoute('frontend.account.order.page');
        } catch (TooManySessions) {
            $this->addFlash(self::DANGER, $this->trans('payCom.checkout.tooMany'));

            return $this->redirectToRoute('frontend.account.order.page');
        } catch (\Throwable $e) {
            $this->logger->error('Pay.com could not start paying an order', ['order_id' => $orderId, 'error' => $e->getMessage()]);
            $this->addFlash(self::DANGER, $this->trans('payCom.checkout.unavailable'));

            return $this->redirectToRoute('frontend.account.edit-order.page', ['orderId' => $orderId]);
        }
        if (!empty($answer['paid'])) {
            return $this->redirectToRoute('frontend.checkout.finish.page', ['orderId' => $orderId]);
        }
        // The Pay.com method the order is paid with: its own option's form, or the card's.
        $shown = $this->paymentOptions->shown($order->getSalesChannelId(), $context->getContext());
        $type = PaymentMethodInstaller::typeOfMethod(OrderReader::transaction($order)?->getPaymentMethod()) ?? PaymentMethods::CARD;
        $options = $this->config->forOrder($context, $order, $answer, \in_array($type, $shown, true) ? $type : PaymentMethods::CARD) + ['methodOptions' => $shown];

        return self::private($this->renderStorefront('@PayDotComPayments/storefront/page/pay-com/pay.html.twig', [
            'payComOrder' => $order,
            'payComOptions' => $options,
            'payComTotal' => Money::fromMinorUnits((int) $answer['amount'], (string) $answer['currency']),
        ]));
    }

    /**
     * Where the shopper lands after paying (or coming back from a provider). The token finds the
     * order; the API, never this request, says whether it is paid.
     */
    #[Route(path: '/pay-com/checkout/return', name: 'frontend.pay-com.checkout.return', methods: ['GET'])]
    public function returnAction(Request $request): Response
    {
        $link = $this->links->byReturnToken((string) $request->query->get('t', ''));
        if ($link === null) {
            $this->addFlash(self::DANGER, $this->trans('payCom.checkout.unknownReturn'));

            return $this->redirectToRoute('frontend.home.page');
        }
        $orderId = $link->getOrderId();

        try {
            $result = $this->settlement->settle($orderId, 'return_url');
            // A bank payment waits days for its funds; its session reads "open" meanwhile.
            $inProgress = $result->outcome === Outcome::PENDING
                && $this->settlement->sessionProgress($link) === Settlement::SESSION_IN_PROGRESS;
        } catch (\Throwable $e) {
            $this->logger->error('Pay.com finalize on return failed', ['order_id' => $orderId, 'error' => $e->getMessage()]);
            $this->addFlash(self::WARNING, $this->trans('payCom.checkout.checking'));

            return $this->redirectToRoute('frontend.checkout.finish.page', ['orderId' => $orderId]);
        }
        if ($inProgress) {
            $this->addFlash(self::INFO, $this->trans('payCom.checkout.inProgress'));
        }
        if ($inProgress || Settlement::holdsPayment($result)) {
            return $this->redirectToRoute('frontend.checkout.finish.page', ['orderId' => $orderId]);
        }
        if ($result->outcome === Outcome::PENDING) {
            $this->addFlash(self::INFO, $this->trans('payCom.checkout.notCompleted'));
        } else {
            $this->addFlash(self::DANGER, $this->trans('payCom.checkout.failed'));
        }

        return $this->redirectToRoute('frontend.account.edit-order.page', ['orderId' => $orderId]);
    }

    /**
     * @template T of Response
     *
     * @param T $response
     *
     * @return T
     */
    private static function private(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('x-robots-tag', 'noindex');

        return $response;
    }
}
