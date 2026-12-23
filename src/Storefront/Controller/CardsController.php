<?php

declare(strict_types=1);

namespace PayCom\Shopware\Storefront\Controller;

use PayCom\Shopware\Config\Settings;
use PayCom\Shopware\SavedCards\CustomerCards;
use PayCom\Shopware\Storefront\CheckoutConfig;
use PayCom\Shopware\Support\Logger;
use PayCom\Shopware\Support\TooManySessions;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Shopware\Storefront\Page\GenericPageLoader;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * My account, Saved cards: the customer's Pay.com cards (brand, last four, expiry), Delete, and Add a
 * card on a setup session (nothing is charged). Customers with an account only.
 */
#[Route(defaults: ['_routeScope' => ['storefront'], '_loginRequired' => true, '_loginRequiredAllowGuest' => false])]
class CardsController extends StorefrontController
{
    public function __construct(
        private readonly CustomerCards $cards,
        private readonly CheckoutConfig $config,
        private readonly Settings $settings,
        private readonly GenericPageLoader $pages,
        private readonly Logger $logger,
    ) {
    }

    #[Route(path: '/account/pay-com/cards', name: 'frontend.pay-com.account.cards', methods: ['GET'])]
    public function page(Request $request, SalesChannelContext $context): Response
    {
        if (!$this->settings->savedCards($context->getSalesChannelId())) {
            return $this->redirectToRoute('frontend.account.home.page');
        }
        $response = $this->renderStorefront('@PayDotComPayments/storefront/page/account/pay-com-cards.html.twig', [
            'page' => $this->pages->load($request, $context),
            'payComCards' => array_map(static fn ($card): array => $card->toPublic(), $this->cards->list($context)),
            'payComAddOptions' => [
                'sessionUrl' => $this->generateUrl('frontend.pay-com.account.cards.session'),
                'saveUrl' => $this->generateUrl('frontend.pay-com.account.cards.save'),
                'sdkUrl' => $this->config->sdkUrl($context->getSalesChannelId()),
            ] + CheckoutConfig::localeOption($context->getLanguageInfo()),
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    #[Route(path: '/pay-com/cards/session', name: 'frontend.pay-com.account.cards.session', defaults: ['XmlHttpRequest' => true], methods: ['POST'])]
    public function session(Request $request, SalesChannelContext $context): JsonResponse
    {
        if ($request->headers->get('x-pay-com-checkout') !== '1') {
            return new JsonResponse(['error' => 'Bad request.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            return new JsonResponse($this->cards->setupSession($context) + ['sdkUrl' => $this->config->sdkUrl($context->getSalesChannelId())]);
        } catch (TooManySessions) {
            return new JsonResponse(['error' => $this->trans('payCom.checkout.tooMany')], Response::HTTP_TOO_MANY_REQUESTS);
        } catch (\Throwable $e) {
            $this->logger->error('Pay.com could not start adding a card', ['error' => $e->getMessage()]);

            return new JsonResponse(['error' => $this->trans('payCom.checkout.unavailable')], Response::HTTP_BAD_GATEWAY);
        }
    }

    #[Route(path: '/pay-com/cards/save', name: 'frontend.pay-com.account.cards.save', defaults: ['XmlHttpRequest' => true], methods: ['POST'])]
    public function save(Request $request, SalesChannelContext $context): JsonResponse
    {
        $body = json_decode((string) $request->getContent(), true);
        $sessionId = \is_array($body) && \is_string($body['sessionId'] ?? null) ? $body['sessionId'] : '';
        if ($request->headers->get('x-pay-com-checkout') !== '1' || !$this->cards->save($context, $sessionId)) {
            return new JsonResponse(['error' => $this->trans('payCom.cards.notSaved')], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse(['redirect' => $this->generateUrl('frontend.pay-com.account.cards')]);
    }

    #[Route(path: '/pay-com/cards/{id}/delete', name: 'frontend.pay-com.account.cards.delete', methods: ['POST'])]
    public function delete(string $id, SalesChannelContext $context): Response
    {
        $deleted = $this->cards->delete($context, $id);
        $this->addFlash($deleted ? self::SUCCESS : self::DANGER, $this->trans($deleted ? 'payCom.cards.deleted' : 'payCom.cards.notDeleted'));

        return $this->redirectToRoute('frontend.pay-com.account.cards');
    }
}
