<?php

declare(strict_types=1);

namespace PayCom\Shopware\Controller;

use PayCom\Shopware\Webhook\WebhookReceiver;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * POST /api/pay-com/webhook/{scope}/{environment}: Pay.com's webhook endpoint for a scope ("all" or a
 * sales channel id) and environment, as Connect created it. No admin authentication: the signature
 * authenticates it. On the API's host, so headless shops without a storefront receive it too.
 */
#[Route(defaults: ['_routeScope' => ['api']])]
class WebhookController extends AbstractController
{
    public function __construct(private readonly WebhookReceiver $receiver)
    {
    }

    #[Route(path: '/api/pay-com/webhook/{scope}/{environment}', name: 'api.pay-com.webhook', defaults: ['auth_required' => false], methods: ['POST'])]
    public function receive(string $scope, string $environment, Request $request): JsonResponse
    {
        if ($scope !== 'all' && !Uuid::isValid($scope)) {
            return new JsonResponse(['error' => 'unknown endpoint'], 404);
        }
        [$status, $body] = $this->receiver->receive(
            $scope === 'all' ? null : $scope,
            $environment,
            (string) $request->headers->get('Pay-Signature', ''),
            (string) $request->getContent()
        );

        return new JsonResponse($body, $status);
    }
}
