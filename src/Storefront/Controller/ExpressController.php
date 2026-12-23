<?php

declare(strict_types=1);

namespace PayCom\Shopware\Storefront\Controller;

use PayCom\Shopware\Api\MissingKey;
use PayCom\Shopware\Express\ExpressCheckout;
use PayCom\Shopware\Express\ExpressRefused;
use PayCom\Shopware\Express\ExpressRestart;
use PayCom\Shopware\Storefront\CheckoutConfig;
use PayCom\Shopware\Support\Logger;
use PayCom\Shopware\Support\TooManySessions;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The express buttons' routes (see ExpressCheckout): start, quote and order, as JSON with the
 * x-pay-com-checkout header. The page never holds a session or anything of the shopper's, so product
 * pages stay cacheable.
 */
#[Route(defaults: ['_routeScope' => ['storefront']])]
class ExpressController extends StorefrontController
{
    public function __construct(
        private readonly ExpressCheckout $express,
        private readonly CheckoutConfig $config,
        private readonly Logger $logger,
    ) {
    }

    #[Route(path: '/pay-com/express/start', name: 'frontend.pay-com.express.start', defaults: ['XmlHttpRequest' => true], methods: ['POST'])]
    public function start(Request $request, SalesChannelContext $context): JsonResponse
    {
        return $this->answer($request, fn (array $body): array => $this->express->start($context, self::place($body), self::product($body))
            + ['sdkUrl' => $this->config->sdkUrl($context->getSalesChannelId())]);
    }

    #[Route(path: '/pay-com/express/quote', name: 'frontend.pay-com.express.quote', defaults: ['XmlHttpRequest' => true], methods: ['POST'])]
    public function quote(Request $request, SalesChannelContext $context): JsonResponse
    {
        return $this->answer($request, fn (array $body): array => $this->express->quote(
            $context,
            self::place($body),
            self::product($body),
            \is_array($body['address'] ?? null) ? $body['address'] : null,
            \is_string($body['shippingOptionId'] ?? null) ? $body['shippingOptionId'] : ''
        ));
    }

    #[Route(path: '/pay-com/express/order', name: 'frontend.pay-com.express.order', defaults: ['XmlHttpRequest' => true], methods: ['POST'])]
    public function order(Request $request, SalesChannelContext $context): JsonResponse
    {
        return $this->answer($request, function (array $body) use ($context): array {
            $answer = $this->express->placeOrder(
                $context,
                self::place($body),
                self::product($body),
                \is_string($body['sessionId'] ?? null) ? $body['sessionId'] : '',
                \is_array($body['payer'] ?? null) ? $body['payer'] : [],
                \is_string($body['shippingOptionId'] ?? null) ? $body['shippingOptionId'] : ''
            );
            // The session cookie follows a guest's new token by itself (Shopware's login event).
            unset($answer['contextToken']);
            $orderId = (string) ($answer['orderId'] ?? '');
            if (!empty($answer['paid'])) {
                $answer['redirect'] = $this->generateUrl('frontend.checkout.finish.page', ['orderId' => $orderId]);
            }
            if (!empty($answer['retry'])) {
                $answer['redirect'] = $this->generateUrl('frontend.pay-com.checkout.pay', ['orderId' => $orderId]);
                $answer['error'] = $this->trans('payCom.checkout.payAgain');
            }

            return $answer;
        });
    }

    /**
     * @param \Closure(array<string, mixed>): array<string, mixed> $handle
     */
    private function answer(Request $request, \Closure $handle): JsonResponse
    {
        if ($request->headers->get('x-pay-com-checkout') !== '1') {
            return self::private(new JsonResponse(['error' => 'Bad request.'], Response::HTTP_BAD_REQUEST));
        }
        $body = $request->request->all();
        if ($body === []) {
            $decoded = json_decode((string) $request->getContent(), true);
            $body = \is_array($decoded) ? $decoded : [];
        }

        try {
            return self::private(new JsonResponse($handle($body)));
        } catch (ExpressRestart $e) {
            return self::private(new JsonResponse(['error' => $this->trans($e->snippet), 'restart' => true], Response::HTTP_CONFLICT));
        } catch (ExpressRefused $e) {
            return self::private(new JsonResponse(['error' => $this->trans($e->snippet)], Response::HTTP_UNPROCESSABLE_ENTITY));
        } catch (TooManySessions) {
            return self::private(new JsonResponse(['error' => $this->trans('payCom.checkout.tooMany')], Response::HTTP_TOO_MANY_REQUESTS));
        } catch (MissingKey) {
            return self::private(new JsonResponse(['error' => $this->trans('payCom.express.unavailable')], Response::HTTP_CONFLICT));
        } catch (\Throwable $e) {
            $this->logger->error('Express checkout failed', ['error' => $e->getMessage()]);

            return self::private(new JsonResponse(['error' => $this->trans('payCom.express.orderFailed')], Response::HTTP_BAD_GATEWAY));
        }
    }

    /** @param array<string, mixed> $body */
    private static function place(array $body): string
    {
        return \is_string($body['place'] ?? null) ? $body['place'] : '';
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>|null
     */
    private static function product(array $body): ?array
    {
        return \is_array($body['product'] ?? null) ? $body['product'] : null;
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
